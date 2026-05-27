<?php
/**
 * Admin dashboard controller for Milner Stats.
 *
 * Registers the admin menu, settings page, and all admin-facing assets.
 * The actual dashboard HTML is in the render_page() method below.
 *
 * @package Milner_Stats
 */

defined( 'ABSPATH' ) || exit;

class WMS_Admin {

	/** Slug used for the top-level admin menu item */
	const MENU_SLUG = 'milner-stats';

	public function init() {
		add_action( 'admin_menu',            [ $this, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// Add a quick "Stats" link to the plugin action links
		add_filter( 'plugin_action_links_' . plugin_basename( WMS_PLUGIN_FILE ),
			[ $this, 'add_action_link' ] );
	}

	// ── Menu ──────────────────────────────────────────────────────────────

	public function register_menu() {
		add_menu_page(
			__( 'Milner Stats', 'milner-stats' ),
			__( 'Milner Stats', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG,
			[ $this, 'render_page' ],
			'dashicons-chart-bar',
			25
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Overview', 'milner-stats' ),
			__( 'Overview', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG,
			[ $this, 'render_page' ]
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'milner-stats' ),
			__( 'Settings', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG . '-settings',
			[ $this, 'render_settings_page' ]
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Diagnostics', 'milner-stats' ),
			__( 'Diagnostics', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG . '-diagnostics',
			[ $this, 'render_diagnostics_page' ]
		);
	}

	// ── Assets ────────────────────────────────────────────────────────────

	public function enqueue_assets( string $hook ) {
		// Only load on our admin pages
		if ( strpos( $hook, self::MENU_SLUG ) === false ) {
			return;
		}

		// Chart.js — bundled locally (wp.org policy: no external script offloading).
		// File: admin/js/vendor/chart.umd.min.js  (Chart.js 4.4.3, UMD build)
		// Download: https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js
		wp_enqueue_script(
			'chartjs',
			WMS_PLUGIN_URL . 'admin/js/vendor/chart.umd.min.js',
			[],
			'4.4.3',
			true
		);

		wp_enqueue_style(
			'wms-admin',
			WMS_PLUGIN_URL . 'admin/css/admin.css',
			[],
			WMS_VERSION
		);

		wp_enqueue_script(
			'wms-admin',
			WMS_PLUGIN_URL . 'admin/js/admin.js',
			[ 'chartjs', 'wp-api-fetch' ],
			WMS_VERSION,
			true
		);

		wp_localize_script( 'wms-admin', 'wmsAdmin', [
			'restBase'   => esc_url_raw( rest_url( 'milner-stats/v1' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'periods'    => WMS_Query::PERIODS,
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'statsBase'  => admin_url( 'admin.php?page=milner-stats&post_id=' ),
			'i18n'       => [
				'showAll'         => __( 'Show All', 'milner-stats' ),
				'showTop10'       => __( 'Top 10',   'milner-stats' ),
				'showAllAriaLabel' => __( 'Show all posts for this period', 'milner-stats' ),
				'showTop10AriaLabel' => __( 'Show only the top 10 posts', 'milner-stats' ),
			],
		] );
	}

	// ── Plugin action links ───────────────────────────────────────────────

	public function add_action_link( array $links ): array {
		$stats_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'admin.php?page=' . self::MENU_SLUG ),
			__( 'Stats', 'milner-stats' )
		);
		array_unshift( $links, $stats_link );
		return $links;
	}

	// ── Main dashboard page ───────────────────────────────────────────────

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'milner-stats' ) );
		}

		// Per-post detail view
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only stats display, no state change.
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( $post_id > 0 ) {
			$this->render_post_page( $post_id );
			return;
		}

		// Pre-fetch all period stats (views + visitors) for initial render
		$all_stats = WMS_Insights::get_all_period_stats();
		$periods   = WMS_Query::PERIODS;

		$card_defs = [
			'day'   => __( 'Last 24 Hours', 'milner-stats' ),
			'week'  => __( 'Last 7 Days',   'milner-stats' ),
			'month' => __( 'Last 30 Days',  'milner-stats' ),
			'year'  => __( 'Last 365 Days', 'milner-stats' ),
		];
		?>
		<div class="wrap wms-wrap">
			<h1 class="wms-heading">
				<span class="dashicons dashicons-chart-bar"></span>
				<?php esc_html_e( 'Milner Stats', 'milner-stats' ); ?>
			</h1>

			<!-- Summary Cards: Views + Visitors split, clearly labelled -->
			<div class="wms-cards">
				<?php foreach ( $card_defs as $key => $label ) :
					$views    = $all_stats[ $key ]['views']    ?? 0;
					$visitors = $all_stats[ $key ]['visitors'] ?? 0;
					?>
					<div class="wms-card" data-period="<?php echo esc_attr( $key ); ?>">
						<span class="wms-card__label"><?php echo esc_html( $label ); ?></span>
						<span class="wms-card__value"><?php echo esc_html( number_format_i18n( $views ) ); ?></span>
						<span class="wms-card__metric-label"><?php esc_html_e( 'Views', 'milner-stats' ); ?></span>
						<div class="wms-card__divider"></div>
						<div class="wms-card__visitor-row">
							<span class="wms-card__visitor-count"><?php echo esc_html( number_format_i18n( $visitors ) ); ?></span>
							<span class="wms-card__visitor-label"><?php esc_html_e( 'Visitors', 'milner-stats' ); ?></span>
						</div>
					</div>
				<?php endforeach; ?>
				<div class="wms-card wms-card--total">
					<span class="wms-card__label"><?php esc_html_e( 'All Time', 'milner-stats' ); ?></span>
					<span class="wms-card__value"><?php echo esc_html( number_format_i18n( $all_stats['total']['views'] ?? 0 ) ); ?></span>
					<span class="wms-card__metric-label"><?php esc_html_e( 'Views', 'milner-stats' ); ?></span>
					<div class="wms-card__divider"></div>
					<div class="wms-card__visitor-row">
						<span class="wms-card__visitor-count"><?php echo esc_html( number_format_i18n( $all_stats['total']['visitors'] ?? 0 ) ); ?></span>
						<span class="wms-card__visitor-label"><?php esc_html_e( 'Visitors', 'milner-stats' ); ?></span>
					</div>
				</div>
			</div>

			<!-- Activity Chart (dual: views + visitors) -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Activity', 'milner-stats' ); ?></h2>
					<div class="wms-chart-controls">
						<button class="wms-btn wms-btn--active" data-range="24h"><?php esc_html_e( '24 Hours', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="7"><?php esc_html_e( '7 Days', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="30"><?php esc_html_e( '30 Days', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="365"><?php esc_html_e( '1 Year', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="1825"><?php esc_html_e( '5 Years', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="3650"><?php esc_html_e( '10 Years', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="all"><?php esc_html_e( 'All Time', 'milner-stats' ); ?></button>
					</div>
				</div>
				<div class="wms-chart-legend">
					<span class="wms-chart-legend-item">
						<span class="wms-legend-dot wms-legend-dot--views"></span>
						<?php esc_html_e( 'Views', 'milner-stats' ); ?>
					</span>
					<span class="wms-chart-legend-item">
						<span class="wms-legend-dot wms-legend-dot--visitors"></span>
						<?php esc_html_e( 'Visitors', 'milner-stats' ); ?>
					</span>
				</div>
				<div class="wms-chart-wrapper">
					<canvas id="wms-activity-chart" aria-label="<?php esc_attr_e( 'Views and visitors over time', 'milner-stats' ); ?>"></canvas>
					<div class="wms-chart-loading" id="wms-chart-loading" aria-live="polite">
						<span class="wms-spinner"></span>
					</div>
				</div>
			</div>

			<!-- Top Posts Table -->
			<div class="wms-section">
				<div class="wms-section__header">
					<div class="wms-section__header-left">
						<h2><?php esc_html_e( 'Top Posts', 'milner-stats' ); ?></h2>
						<button
							id="wms-toggle-all-posts"
							class="wms-btn wms-btn--toggle"
							data-showing="10"
							aria-label="<?php esc_attr_e( 'Show all posts for this period', 'milner-stats' ); ?>"
						>
							<?php esc_html_e( 'Show All', 'milner-stats' ); ?>
						</button>
					</div>
					<div class="wms-period-tabs" role="tablist">
						<?php foreach ( $periods as $p ) : ?>
							<button
								class="wms-tab <?php echo 'day' === $p ? 'wms-tab--active' : ''; ?>"
								data-period="<?php echo esc_attr( $p ); ?>"
								role="tab"
								aria-selected="<?php echo 'day' === $p ? 'true' : 'false'; ?>"
							>
								<?php echo esc_html( self::period_label( $p ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>
				<div id="wms-top-posts" class="wms-table-wrapper">
					<div class="wms-table-loading" aria-live="polite">
						<span class="wms-spinner"></span>
						<span><?php esc_html_e( 'Loading…', 'milner-stats' ); ?></span>
					</div>
				</div>
			</div>

			<!-- Trending Posts -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2>🔥 <?php esc_html_e( 'Trending Now', 'milner-stats' ); ?></h2>
					<span class="wms-section__hint">
						<?php esc_html_e( 'Posts with unusually high views today vs. their 30-day average', 'milner-stats' ); ?>
					</span>
				</div>
				<div id="wms-trending-posts" class="wms-table-wrapper">
					<div class="wms-table-loading" aria-live="polite">
						<span class="wms-spinner"></span>
						<span><?php esc_html_e( 'Loading…', 'milner-stats' ); ?></span>
					</div>
				</div>
			</div>

			<!-- ═══════════════════════════════════════════════════════════════
			     INSIGHTS: Referrers, Search Terms, Outlinks
			     ═══════════════════════════════════════════════════════════ -->

			<!-- Referrers & Search Terms -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Referrers &amp; Search Terms', 'milner-stats' ); ?></h2>
					<div class="wms-period-tabs wms-insights-tabs" role="tablist" data-insights-section="referrers">
						<?php foreach ( $periods as $p ) : ?>
							<button
								class="wms-tab <?php echo 'day' === $p ? 'wms-tab--active' : ''; ?>"
								data-period="<?php echo esc_attr( $p ); ?>"
								role="tab"
								aria-selected="<?php echo 'day' === $p ? 'true' : 'false'; ?>"
							>
								<?php echo esc_html( self::period_label( $p ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>

				<!-- Referrer summary bar -->
				<div id="wms-referrer-summary" class="wms-insights-summary">
					<div class="wms-table-loading" aria-live="polite">
						<span class="wms-spinner"></span>
					</div>
				</div>

				<!-- Two-column: referrers + search terms -->
				<div class="wms-insights-cols">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-admin-links"></span>
							<?php esc_html_e( 'Top Referrers', 'milner-stats' ); ?>
						</h3>
						<div id="wms-referrers-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-search"></span>
							<?php esc_html_e( 'Search Terms', 'milner-stats' ); ?>
						</h3>
						<div id="wms-search-terms-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
				</div>
			</div>

			<!-- Outbound Links -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Outbound Links', 'milner-stats' ); ?></h2>
					<div class="wms-period-tabs wms-insights-tabs" role="tablist" data-insights-section="outlinks">
						<?php foreach ( $periods as $p ) : ?>
							<button
								class="wms-tab <?php echo 'day' === $p ? 'wms-tab--active' : ''; ?>"
								data-period="<?php echo esc_attr( $p ); ?>"
								role="tab"
								aria-selected="<?php echo 'day' === $p ? 'true' : 'false'; ?>"
							>
								<?php echo esc_html( self::period_label( $p ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="wms-insights-cols">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-external"></span>
							<?php esc_html_e( 'Top Links Clicked', 'milner-stats' ); ?>
						</h3>
						<div id="wms-outlinks-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-networking"></span>
							<?php esc_html_e( 'Top Domains Clicked', 'milner-stats' ); ?>
						</h3>
						<div id="wms-outlink-domains-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
				</div>
			</div>

		</div><!-- .wms-wrap -->
		<?php
	}

	// ── Per-post detail page ──────────────────────────────────────────────

	private function render_post_page( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Post not found.', 'milner-stats' ) . '</p></div>';
			return;
		}

		$counts           = WMS_Query::get_post_counts( $post_id );
		$referrers        = WMS_Referrer_Query::get_top_referrers_for_post( $post_id, 20 );
		$search_terms     = WMS_Referrer_Query::get_top_search_terms_for_post( $post_id, 20 );
		$internal_refs    = WMS_Referrer_Query::get_top_internal_referrers_for_post( $post_id, 20 );

		// Pre-fetch all chart datasets server-side
		$datasets = [
			'today' => WMS_Query::get_hourly_views_for_post( $post_id ),
			'week'  => WMS_Query::get_daily_views_for_post( $post_id, 7 ),
			'month' => WMS_Query::get_daily_views_for_post( $post_id, 30 ),
			'year'  => WMS_Query::get_monthly_views_for_post( $post_id, 365 ),
			'all'   => WMS_Query::get_monthly_views_for_post( $post_id, 0 ),
		];

		// Attach chart init AFTER Chart.js loads in the footer
		wp_add_inline_script( 'chartjs', '(function() {
			var datasets = ' . wp_json_encode( $datasets ) . ';
			var canvas   = document.getElementById("wms-post-chart");
			if (!canvas) return;
			var chart = null;
			function renderChart(key) {
				var rows   = datasets[key] || [];
				var labels = rows.map(function(r) { return r.label; });
				var views  = rows.map(function(r) { return r.views; });
				if (chart) {
					chart.data.labels           = labels;
					chart.data.datasets[0].data = views;
					chart.update();
				} else {
					chart = new Chart(canvas.getContext("2d"), {
						type: "bar",
						data: {
							labels: labels,
							datasets: [{
								label: "' . esc_js( __( 'Views', 'milner-stats' ) ) . '",
								data: views,
								backgroundColor: "rgba(34,113,177,0.18)",
								borderColor:     "rgba(34,113,177,0.7)",
								borderWidth: 1,
								borderRadius: 3
							}]
						},
						options: {
							responsive: true,
							maintainAspectRatio: false,
							animation: false,
							plugins: {
								legend: { display: false },
								tooltip: { callbacks: { label: function(c) { return c.parsed.y + " views"; } } }
							},
							scales: {
								x: { ticks: { maxTicksLimit: 12, font: { size: 11 } } },
								y: { beginAtZero: true, ticks: { precision: 0 } }
							}
						}
					});
				}
			}
			renderChart("all");
			var tabs = document.getElementById("wms-post-chart-tabs");
			if (tabs) {
				tabs.addEventListener("click", function(e) {
					var btn = e.target.closest("button[data-chart]");
					if (!btn) return;
					tabs.querySelectorAll(".wms-btn").forEach(function(b) { b.classList.remove("wms-btn--active"); });
					btn.classList.add("wms-btn--active");
					renderChart(btn.dataset.chart);
				});
			}
		})();', 'after' );

		$period_labels = [
			'day'   => __( 'Today',      'milner-stats' ),
			'week'  => __( 'This Week',  'milner-stats' ),
			'month' => __( 'This Month', 'milner-stats' ),
			'year'  => __( 'This Year',  'milner-stats' ),
			'total' => __( 'All Time',   'milner-stats' ),
		];

		$chart_tabs = [
			'today' => __( 'Today',      'milner-stats' ),
			'week'  => __( 'This Week',  'milner-stats' ),
			'month' => __( 'This Month', 'milner-stats' ),
			'year'  => __( 'This Year',  'milner-stats' ),
			'all'   => __( 'All Time',   'milner-stats' ),
		];

		$back_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		?>
		<div class="wrap wms-wrap">

			<div class="wms-post-breadcrumb">
				<a href="<?php echo esc_url( $back_url ); ?>">
					&larr; <?php esc_html_e( 'Milner Stats', 'milner-stats' ); ?>
				</a>
			</div>

			<h1 class="wms-heading" style="margin-top:8px;">
				<?php echo esc_html( get_the_title( $post ) ); ?>
			</h1>

			<p class="wms-post-actions">
				<a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'View post', 'milner-stats' ); ?> &nearr;
				</a>
				&nbsp;&middot;&nbsp;
				<a href="<?php echo esc_url( get_edit_post_link( $post_id ) ); ?>">
					<?php esc_html_e( 'Edit post', 'milner-stats' ); ?>
				</a>
			</p>

			<!-- Period breakdown cards -->
			<div class="wms-cards">
				<?php foreach ( $period_labels as $key => $label ) : ?>
					<div class="wms-card">
						<span class="wms-card__label"><?php echo esc_html( $label ); ?></span>
						<span class="wms-card__value"><?php echo esc_html( number_format_i18n( $counts[ $key ] ?? 0 ) ); ?></span>
						<span class="wms-card__metric-label"><?php esc_html_e( 'Views', 'milner-stats' ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<!-- Activity chart with period tabs -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Activity', 'milner-stats' ); ?></h2>
					<div class="wms-chart-controls" id="wms-post-chart-tabs">
						<?php foreach ( $chart_tabs as $key => $label ) : ?>
							<button
								class="wms-btn<?php echo 'all' === $key ? ' wms-btn--active' : ''; ?>"
								data-chart="<?php echo esc_attr( $key ); ?>"
							>
								<?php echo esc_html( $label ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>
				<div class="wms-chart-wrapper">
					<canvas id="wms-post-chart"></canvas>
				</div>
			</div>

			<?php if ( ! empty( $referrers ) || ! empty( $search_terms ) || ! empty( $internal_refs ) ) : ?>
			<!-- Referrers & Search Terms for this post -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Referrers &amp; Search Terms', 'milner-stats' ); ?></h2>
				</div>
				<div class="wms-insights-cols">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-admin-links"></span>
							<?php esc_html_e( 'Top Referrers', 'milner-stats' ); ?>
						</h3>
						<?php if ( ! empty( $referrers ) ) : ?>
							<table class="wms-referrer-table">
								<tbody>
								<?php foreach ( $referrers as $ref ) : ?>
									<tr>
										<td class="wms-referrer-table__host"><?php echo esc_html( $ref->referrer_host ); ?></td>
										<td class="wms-referrer-table__count"><?php echo esc_html( number_format_i18n( $ref->visits ) ); ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						<?php else : ?>
							<p class="wms-no-data"><?php esc_html_e( 'No referrer data for this post yet.', 'milner-stats' ); ?></p>
						<?php endif; ?>
					</div>
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-search"></span>
							<?php esc_html_e( 'Search Terms', 'milner-stats' ); ?>
						</h3>
						<?php if ( ! empty( $search_terms ) ) : ?>
							<table class="wms-referrer-table">
								<tbody>
								<?php foreach ( $search_terms as $term ) : ?>
									<tr>
										<td class="wms-referrer-table__host"><?php echo esc_html( $term->search_term ); ?></td>
										<td class="wms-referrer-table__count"><?php echo esc_html( number_format_i18n( $term->count ) ); ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						<?php else : ?>
							<p class="wms-no-data"><?php esc_html_e( 'No search term data for this post yet.', 'milner-stats' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<?php if ( ! empty( $internal_refs ) ) : ?>
				<div class="wms-insights-cols wms-insights-cols--single">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-randomize"></span>
							<?php esc_html_e( 'Internal Links', 'milner-stats' ); ?>
						</h3>
						<table class="wms-referrer-table">
							<tbody>
							<?php foreach ( $internal_refs as $ref ) : ?>
								<tr>
									<td class="wms-referrer-table__host">
										<a href="<?php echo esc_url( home_url( $ref->referrer_path ) ); ?>" target="_blank" rel="noopener">
											<?php echo esc_html( $ref->referrer_path ); ?>
										</a>
									</td>
									<td class="wms-referrer-table__count"><?php echo esc_html( number_format_i18n( $ref->visits ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
				<?php endif; ?>
			</div>

			<?php endif; ?>

		</div>

		<style>
		.wms-post-breadcrumb { font-size: 13px; margin-bottom: 4px; }
		.wms-post-breadcrumb a { text-decoration: none; color: #2271b1; }
		.wms-post-breadcrumb a:hover { text-decoration: underline; }
		.wms-post-actions { font-size: 13px; color: #666; margin: 0 0 16px; }
		.wms-post-actions a { color: #2271b1; text-decoration: none; }
		.wms-post-actions a:hover { text-decoration: underline; }
		.wms-referrer-table { width: 100%; border-collapse: collapse; font-size: 13px; }
		.wms-referrer-table tr { border-bottom: 1px solid #f0f0f0; }
		.wms-referrer-table tr:last-child { border-bottom: none; }
		.wms-referrer-table__host { padding: 9px 8px 9px 16px; color: #1d2327; word-break: break-all; }
		.wms-referrer-table__count { padding: 9px 16px 9px 0; text-align: right; font-weight: 600; color: #2271b1; white-space: nowrap; }
		.wms-no-data { color: #888; font-style: italic; font-size: 13px; margin: 0; padding: 12px 16px; }
		</style>
		<?php
	}

	// ── Settings page ─────────────────────────────────────────────────────

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'milner-stats' ) );
		}

		// Save settings
		if ( isset( $_POST['wms_save_settings'] ) ) {
			check_admin_referer( 'wms_settings_save' );

			update_option( 'wms_skip_admin_views',   isset( $_POST['wms_skip_admin_views'] ) ? 1 : 0 );
			update_option( 'wms_track_post_types',   array_map( 'sanitize_key', (array) ( $_POST['wms_track_post_types'] ?? [] ) ) );
			update_option( 'wms_dedup_window',       absint( $_POST['wms_dedup_window'] ?? 30 ) );

			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Settings saved.', 'milner-stats' )
				. '</p></div>';
		}

		$skip_admin      = get_option( 'wms_skip_admin_views', 1 );
		$tracked_types   = get_option( 'wms_track_post_types', [ 'post', 'page' ] );
		$dedup_window    = get_option( 'wms_dedup_window', 30 );
		$all_post_types  = get_post_types( [ 'public' => true ], 'objects' );

		?>
		<div class="wrap wms-wrap">
			<h1><?php esc_html_e( 'Milner Stats — Settings', 'milner-stats' ); ?></h1>

			<form method="post" action="">
				<?php wp_nonce_field( 'wms_settings_save' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Skip Admin Views', 'milner-stats' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wms_skip_admin_views" value="1" <?php checked( $skip_admin, 1 ); ?>>
								<?php esc_html_e( "Don't count views from editors and administrators", 'milner-stats' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tracked Post Types', 'milner-stats' ); ?></th>
						<td>
							<?php foreach ( $all_post_types as $pt ) : ?>
								<label style="display:block;margin-bottom:6px">
									<input type="checkbox"
										name="wms_track_post_types[]"
										value="<?php echo esc_attr( $pt->name ); ?>"
										<?php checked( in_array( $pt->name, (array) $tracked_types, true ) ); ?>>
									<?php echo esc_html( $pt->label ); ?>
									<code style="font-size:11px;opacity:.6">(<?php echo esc_html( $pt->name ); ?>)</code>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Deduplication Window', 'milner-stats' ); ?></th>
						<td>
							<input type="number" name="wms_dedup_window"
								value="<?php echo esc_attr( $dedup_window ); ?>"
								min="5" max="1440" step="5" style="width:80px">
							<?php esc_html_e( 'minutes', 'milner-stats' ); ?>
							<p class="description">
								<?php esc_html_e( 'Minimum time before the same visitor counts as a new view.', 'milner-stats' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" name="wms_save_settings" class="button button-primary">
						<?php esc_html_e( 'Save Settings', 'milner-stats' ); ?>
					</button>
				</p>
			</form>

		</div>
		<?php
	}

	// ── Diagnostics page ─────────────────────────────────────────────────

	public function render_diagnostics_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'milner-stats' ) );
		}

		global $wpdb;

		// ── Action: Re-run Setup ──────────────────────────────────────────────
		if ( isset( $_GET['wms_rerun_setup'] ) && check_admin_referer( 'wms_rerun_setup' ) ) {
			WMS_Activator::activate();
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Setup re-run. Tables created/updated.', 'milner-stats' )
				. '</p></div>';
		}

		// ── Action: Insert Test External Referrer ─────────────────────────────
		if ( isset( $_GET['wms_test_referrer'] ) && check_admin_referer( 'wms_test_referrer' ) ) {
			$ref_table = $wpdb->prefix . WMS_REFERRERS_TABLE;
			$views_table = $wpdb->prefix . WMS_TABLE_NAME;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$first_post_id = (int) $wpdb->get_var( "SELECT post_id FROM {$views_table} ORDER BY id DESC LIMIT 1" );
			if ( $first_post_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test action, intentionally direct.
				$wpdb->insert( $ref_table, [
					'post_id'       => $first_post_id,
					'viewed_at'     => current_time( 'mysql', true ),
					'referrer_url'  => 'https://example.com/test-page',
					'referrer_host' => 'example.com',
					'search_term'   => '',
				], [ '%d', '%s', '%s', '%s', '%s' ] );
				echo '<div class="notice notice-success is-dismissible"><p>'
					. esc_html__( 'Test external referrer inserted.', 'milner-stats' )
					. '</p></div>';
			} else {
				echo '<div class="notice notice-warning is-dismissible"><p>'
					. esc_html__( 'No views found to attach a test referrer to. Visit a tracked post first.', 'milner-stats' )
					. '</p></div>';
			}
		}

		// ── Action: Insert Test Internal Referrer ─────────────────────────────
		if ( isset( $_GET['wms_test_internal_ref'] ) && check_admin_referer( 'wms_test_internal_ref' ) ) {
			$int_table   = $wpdb->prefix . WMS_INTERNAL_REFS_TABLE;
			$views_table = $wpdb->prefix . WMS_TABLE_NAME;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$first_post_id = (int) $wpdb->get_var( "SELECT post_id FROM {$views_table} ORDER BY id DESC LIMIT 1" );
			if ( $first_post_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test action, intentionally direct.
				$wpdb->insert( $int_table, [
					'view_id'       => 0,
					'post_id'       => $first_post_id,
					'viewed_at'     => current_time( 'mysql', true ),
					'referrer_url'  => home_url( '/' ),
					'referrer_path' => '/',
				], [ '%d', '%d', '%s', '%s', '%s' ] );
				echo '<div class="notice notice-success is-dismissible"><p>'
					. esc_html__( 'Test internal referrer inserted.', 'milner-stats' )
					. '</p></div>';
			} else {
				echo '<div class="notice notice-warning is-dismissible"><p>'
					. esc_html__( 'No views found to attach a test referrer to. Visit a tracked post first.', 'milner-stats' )
					. '</p></div>';
			}
		}

		// ── Action: Fix Historical Visitor Counts ─────────────────────────────
		if ( isset( $_GET['wms_fix_visitors'] ) && check_admin_referer( 'wms_fix_visitors' ) ) {
			$result = self::run_visitor_migration();
			if ( is_wp_error( $result ) ) {
				echo '<div class="notice notice-error is-dismissible"><p>'
					. esc_html( $result->get_error_message() )
					. '</p></div>';
			} else {
				echo '<div class="notice notice-success is-dismissible"><p>'
					. sprintf(
						/* translators: %d: number of rows updated */
						esc_html__( 'Done. %d rows updated.', 'milner-stats' ),
						absint( $result )
					)
					. '</p></div>';
			}
		}

		// ── Table health check ────────────────────────────────────────────────
		$tables_info = [];
		$check_tables = [
			WMS_TABLE_NAME          => 'Page Views',
			WMS_REFERRERS_TABLE     => 'External Referrers',
			WMS_INTERNAL_REFS_TABLE => 'Internal Referrers',
			WMS_OUTLINKS_TABLE      => 'Outbound Links',
		];
		foreach ( $check_tables as $table_suffix => $label ) {
			$full   = $wpdb->prefix . $table_suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off diagnostic query; caching not appropriate.
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $full ) ) === $full;
			$count  = $exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$full}`" ) : null; // phpcs:ignore
			$tables_info[] = [ 'label' => $label, 'table' => $full, 'exists' => $exists, 'count' => $count ];
		}

		// ── Last 5 external referrers ─────────────────────────────────────────
		$refs_table = $wpdb->prefix . WMS_REFERRERS_TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic query; caching not appropriate.
		$refs_exist  = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $refs_table ) ) === $refs_table;
		$recent_refs = [];
		if ( $refs_exist ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$recent_refs = $wpdb->get_results( "SELECT referrer_host, search_term, viewed_at FROM `{$refs_table}` ORDER BY id DESC LIMIT 5" );
		}

		// ── Last N internal referrers ─────────────────────────────────────────
		$int_refs_table = $wpdb->prefix . WMS_INTERNAL_REFS_TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic query; caching not appropriate.
		$int_refs_exist        = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $int_refs_table ) ) === $int_refs_table;
		$recent_int_refs       = [];
		$allowed_int_ref_limits = [ 10, 25, 50 ];
		$int_refs_limit        = isset( $_GET['wms_int_refs_limit'] ) ? (int) $_GET['wms_int_refs_limit'] : 10; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only preference, no state change.
		if ( ! in_array( $int_refs_limit, $allowed_int_ref_limits, true ) ) {
			$int_refs_limit = 10;
		}
		if ( $int_refs_exist ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$recent_int_refs = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, referrer_path, viewed_at FROM `{$int_refs_table}` ORDER BY id DESC LIMIT %d", $int_refs_limit ) );
		}

		// ── User agents (last 24h) ────────────────────────────────────────────
		$views_table = $wpdb->prefix . WMS_TABLE_NAME;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- diagnostic query, intentionally direct; $views_table is $wpdb->prefix + plugin constant.
		$recent_uas = $wpdb->get_results(
			"SELECT user_agent, COUNT(*) as cnt
			 FROM {$views_table}
			 WHERE viewed_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
			   AND user_agent != ''
			 GROUP BY user_agent
			 ORDER BY cnt DESC
			 LIMIT 15"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap wms-wrap">
			<h1><?php esc_html_e( 'Milner Stats — Diagnostics', 'milner-stats' ); ?></h1>

			<h2><?php esc_html_e( 'Database Tables', 'milner-stats' ); ?></h2>
			<table class="widefat striped" style="max-width:650px;margin-bottom:16px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Table', 'milner-stats' ); ?></th>
						<th><?php esc_html_e( 'Status', 'milner-stats' ); ?></th>
						<th><?php esc_html_e( 'Rows', 'milner-stats' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $tables_info as $t ) : ?>
					<tr>
						<td><code><?php echo esc_html( $t['table'] ); ?></code><br>
							<small><?php echo esc_html( $t['label'] ); ?></small>
						</td>
						<td>
							<?php if ( $t['exists'] ) : ?>
								<span style="color:#00a32a">&#x2714; <?php esc_html_e( 'Exists', 'milner-stats' ); ?></span>
							<?php else : ?>
								<span style="color:#d63638">&#x2718; <?php esc_html_e( 'MISSING — click "Re-run Setup" below', 'milner-stats' ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<?php echo $t['exists'] ? esc_html( number_format_i18n( $t['count'] ) ) : '—'; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $refs_exist ) : ?>
				<h3 style="font-size:14px;margin-bottom:6px"><?php esc_html_e( 'Last 5 External Referrer Records', 'milner-stats' ); ?></h3>
				<?php if ( $recent_refs ) : ?>
					<table class="widefat striped" style="max-width:650px;margin-bottom:16px">
						<thead><tr>
							<th><?php esc_html_e( 'Referrer Host', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Search Term', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Viewed At (UTC)', 'milner-stats' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $recent_refs as $r ) : ?>
							<tr>
								<td><?php echo esc_html( $r->referrer_host ); ?></td>
								<td><?php echo esc_html( $r->search_term ?: '—' ); ?></td>
								<td><?php echo esc_html( $r->viewed_at ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php else : ?>
					<p style="color:#666;font-style:italic"><?php esc_html_e( 'No referrer records yet.', 'milner-stats' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $int_refs_exist ) : ?>
				<div style="display:flex;align-items:baseline;gap:12px;margin-bottom:6px">
					<h3 style="font-size:14px;margin:0">
						<?php
						printf(
							/* translators: %d: number of records shown */
							esc_html__( 'Last %d Internal Referrer Records', 'milner-stats' ),
							absint( $int_refs_limit )
						);
						?>
					</h3>
					<form method="get" style="margin:0">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG . '-diagnostics' ); ?>">
						<select name="wms_int_refs_limit" onchange="this.form.submit()" style="font-size:12px">
							<?php foreach ( $allowed_int_ref_limits as $limit_opt ) : ?>
								<option value="<?php echo esc_attr( $limit_opt ); ?>"<?php selected( $int_refs_limit, $limit_opt ); ?>>
									<?php echo esc_html( $limit_opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</form>
				</div>
				<?php if ( $recent_int_refs ) : ?>
					<table class="widefat striped" style="max-width:650px;margin-bottom:16px">
						<thead><tr>
							<th><?php esc_html_e( 'Post ID', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Referrer Path', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Viewed At (UTC)', 'milner-stats' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $recent_int_refs as $r ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=milner-stats&post_id=' . absint( $r->post_id ) ) ); ?>">
										<?php echo esc_html( $r->post_id ); ?>
									</a>
								</td>
								<td><?php echo esc_html( $r->referrer_path ); ?></td>
								<td><?php echo esc_html( $r->viewed_at ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php else : ?>
					<p style="color:#666;font-style:italic"><?php esc_html_e( 'No internal referrer records yet.', 'milner-stats' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $recent_uas ) : ?>
				<h3 style="font-size:14px;margin:16px 0 6px"><?php esc_html_e( 'User Agents (Last 24h, recorded views only)', 'milner-stats' ); ?></h3>
				<table class="widefat striped" style="max-width:750px;margin-bottom:16px">
					<thead><tr>
						<th><?php esc_html_e( 'User Agent', 'milner-stats' ); ?></th>
						<th style="width:60px;text-align:right"><?php esc_html_e( 'Views', 'milner-stats' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $recent_uas as $ua_row ) : ?>
						<tr>
							<td style="font-size:11px;word-break:break-all"><?php echo esc_html( $ua_row->user_agent ); ?></td>
							<td style="text-align:right;font-weight:600"><?php echo esc_html( number_format_i18n( $ua_row->cnt ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_rerun_setup=1&_wpnonce=' . wp_create_nonce( 'wms_rerun_setup' ) ) ); ?>"
				   class="button button-primary">
					<?php esc_html_e( 'Re-run Setup (create missing tables)', 'milner-stats' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_test_referrer=1&_wpnonce=' . wp_create_nonce( 'wms_test_referrer' ) ) ); ?>"
				   class="button">
					<?php esc_html_e( 'Insert Test External Referrer', 'milner-stats' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_test_internal_ref=1&_wpnonce=' . wp_create_nonce( 'wms_test_internal_ref' ) ) ); ?>"
				   class="button">
					<?php esc_html_e( 'Insert Test Internal Referrer', 'milner-stats' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_fix_visitors=1&_wpnonce=' . wp_create_nonce( 'wms_fix_visitors' ) ) ); ?>"
				   class="button"
				   onclick="return confirm('<?php echo esc_js( __( 'This will recompute all historical visitor data to fix the pre-v1.1.0 counting bug. It may take a few seconds on large datasets. Continue?', 'milner-stats' ) ); ?>')">
					<?php esc_html_e( 'Fix Historical Visitor Counts', 'milner-stats' ); ?>
				</a>
			</p>

			<div style="background:#f9f9f9;border:1px solid #ddd;border-radius:6px;padding:14px 16px;margin-top:16px;font-size:13px;line-height:1.6">
				<strong><?php esc_html_e( 'How referrer tracking works', 'milner-stats' ); ?></strong>
				<p style="margin:6px 0 0"><?php esc_html_e( 'External referrers are recorded when a visitor arrives from another website. Internal referrers are recorded when a visitor navigates from one page on your site to another.', 'milner-stats' ); ?></p>
				<p style="margin:4px 0 0"><?php esc_html_e( 'Direct traffic (typing the URL, bookmarks, emails) has no referrer by design — this is how browsers work.', 'milner-stats' ); ?></p>
				<p style="margin:4px 0 0;color:#888"><?php esc_html_e( 'Note: Google and most major search engines hide search terms for privacy reasons. You will see "google.com" as a referrer domain but the search term may be empty.', 'milner-stats' ); ?></p>
			</div>

			<p style="color:#666;font-size:12px;margin-top:10px">
				<?php esc_html_e( 'Plugin version:', 'milner-stats' ); ?> <?php echo esc_html( WMS_VERSION ); ?>
				| <?php esc_html_e( 'DB schema version:', 'milner-stats' ); ?> <?php echo esc_html( get_option( 'wms_db_version', 'none' ) ); ?>
			</p>
		</div>
		<?php
	}

	// ── Static helpers ────────────────────────────────────────────────────

	/**
	 * Recompute is_new_visitor for all historical rows.
	 *
	 * The pre-v1.1.0 bug scoped "new visitor" per post instead of per site,
	 * so almost every row had is_new_visitor = 1. This migration corrects that
	 * by marking only the earliest view per (ip_hash, local calendar-day) as 1.
	 *
	 * Strategy (two-pass, no temp table needed):
	 *   1. Reset every row to is_new_visitor = 0.
	 *   2. Set is_new_visitor = 1 on the MIN(id) per (ip_hash, day).
	 *
	 * Uses the site timezone for day boundaries so "day" matches the dashboard.
	 *
	 * @return int|WP_Error  Number of rows updated (step 2), or WP_Error on failure.
	 */
	public static function run_visitor_migration() {
		global $wpdb;
		$table  = $wpdb->prefix . WMS_TABLE_NAME;

		// Derive site UTC offset for CONVERT_TZ (same logic as WMS_Insights)
		$tz             = wp_timezone();
		$now_local      = new \DateTimeImmutable( 'now', $tz );
		$offset_seconds = $now_local->getOffset();
		$sign           = $offset_seconds >= 0 ? '+' : '-';
		$abs            = abs( $offset_seconds );
		$tz_off         = sprintf( '%s%02d:%02d', $sign, (int) floor( $abs / 3600 ), (int) ( ( $abs % 3600 ) / 60 ) );

		// Step 1: reset all rows to 0
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$reset = $wpdb->query( "UPDATE {$table} SET is_new_visitor = 0" );
		if ( false === $reset ) {
			return new \WP_Error( 'migration_failed', $wpdb->last_error );
		}

		// Step 2: mark the first view of each ip_hash per local calendar-day as 1.
		// We find the MIN(id) per (ip_hash, local-day) via a subquery, then UPDATE.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- migration query, intentionally direct.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- migration query, intentionally direct; $table is $wpdb->prefix + plugin constant.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} v
				 INNER JOIN (
				     SELECT MIN(id) AS first_id
				     FROM   {$table}
				     GROUP  BY ip_hash, DATE( CONVERT_TZ(viewed_at, '+00:00', %s) )
				 ) AS first_views ON v.id = first_views.first_id
				 SET v.is_new_visitor = 1",
				$tz_off
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $updated ) {
			return new \WP_Error( 'migration_failed', $wpdb->last_error );
		}

		// Flush stats cache so the dashboard reflects the corrected numbers immediately
		wp_cache_flush_group( 'wms_stats' );

		return $updated;
	}

	public static function period_label( string $period ): string {
		$labels = [
			'day'   => __( 'Today', 'milner-stats' ),
			'week'  => __( 'This Week', 'milner-stats' ),
			'month' => __( 'This Month', 'milner-stats' ),
			'year'  => __( 'This Year', 'milner-stats' ),
		];
		return $labels[ $period ] ?? ucfirst( $period );
	}
}
			25
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Overview', 'milner-stats' ),
			__( 'Overview', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG,
			[ $this, 'render_page' ]
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'milner-stats' ),
			__( 'Settings', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG . '-settings',
			[ $this, 'render_settings_page' ]
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Diagnostics', 'milner-stats' ),
			__( 'Diagnostics', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG . '-diagnostics',
			[ $this, 'render_diagnostics_page' ]
		);
	}

	// ── Assets ────────────────────────────────────────────────────────────

	public function enqueue_assets( string $hook ) {
		// Only load on our admin pages
		if ( strpos( $hook, self::MENU_SLUG ) === false ) {
			return;
		}

		// Chart.js — bundled locally (wp.org policy: no external script offloading).
		// File: admin/js/vendor/chart.umd.min.js  (Chart.js 4.4.3, UMD build)
		// Download: https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js
		wp_enqueue_script(
			'chartjs',
			WMS_PLUGIN_URL . 'admin/js/vendor/chart.umd.min.js',
			[],
			'4.4.3',
			true
		);

		wp_enqueue_style(
			'wms-admin',
			WMS_PLUGIN_URL . 'admin/css/admin.css',
			[],
			WMS_VERSION
		);

		wp_enqueue_script(
			'wms-admin',
			WMS_PLUGIN_URL . 'admin/js/admin.js',
			[ 'chartjs', 'wp-api-fetch' ],
			WMS_VERSION,
			true
		);

		wp_localize_script( 'wms-admin', 'wmsAdmin', [
			'restBase'   => esc_url_raw( rest_url( 'milner-stats/v1' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'periods'    => WMS_Query::PERIODS,
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'statsBase'  => admin_url( 'admin.php?page=milner-stats&post_id=' ),
			'i18n'       => [
				'showAll'         => __( 'Show All', 'milner-stats' ),
				'showTop10'       => __( 'Top 10',   'milner-stats' ),
				'showAllAriaLabel' => __( 'Show all posts for this period', 'milner-stats' ),
				'showTop10AriaLabel' => __( 'Show only the top 10 posts', 'milner-stats' ),
			],
		] );
	}

	// ── Plugin action links ───────────────────────────────────────────────

	public function add_action_link( array $links ): array {
		$stats_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'admin.php?page=' . self::MENU_SLUG ),
			__( 'Stats', 'milner-stats' )
		);
		array_unshift( $links, $stats_link );
		return $links;
	}

	// ── Main dashboard page ───────────────────────────────────────────────

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'milner-stats' ) );
		}

		// Per-post detail view
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only stats display, no state change.
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( $post_id > 0 ) {
			$this->render_post_page( $post_id );
			return;
		}

		// Pre-fetch all period stats (views + visitors) for initial render
		$all_stats = WMS_Insights::get_all_period_stats();
		$periods   = WMS_Query::PERIODS;

		$card_defs = [
			'day'   => __( 'Last 24 Hours', 'milner-stats' ),
			'week'  => __( 'Last 7 Days',   'milner-stats' ),
			'month' => __( 'Last 30 Days',  'milner-stats' ),
			'year'  => __( 'Last 365 Days', 'milner-stats' ),
		];
		?>
		<div class="wrap wms-wrap">
			<h1 class="wms-heading">
				<span class="dashicons dashicons-chart-bar"></span>
				<?php esc_html_e( 'Milner Stats', 'milner-stats' ); ?>
			</h1>

			<!-- Summary Cards: Views + Visitors split, clearly labelled -->
			<div class="wms-cards">
				<?php foreach ( $card_defs as $key => $label ) :
					$views    = $all_stats[ $key ]['views']    ?? 0;
					$visitors = $all_stats[ $key ]['visitors'] ?? 0;
					?>
					<div class="wms-card" data-period="<?php echo esc_attr( $key ); ?>">
						<span class="wms-card__label"><?php echo esc_html( $label ); ?></span>
						<span class="wms-card__value"><?php echo esc_html( number_format_i18n( $views ) ); ?></span>
						<span class="wms-card__metric-label"><?php esc_html_e( 'Views', 'milner-stats' ); ?></span>
						<div class="wms-card__divider"></div>
						<div class="wms-card__visitor-row">
							<span class="wms-card__visitor-count"><?php echo esc_html( number_format_i18n( $visitors ) ); ?></span>
							<span class="wms-card__visitor-label"><?php esc_html_e( 'Visitors', 'milner-stats' ); ?></span>
						</div>
					</div>
				<?php endforeach; ?>
				<div class="wms-card wms-card--total">
					<span class="wms-card__label"><?php esc_html_e( 'All Time', 'milner-stats' ); ?></span>
					<span class="wms-card__value"><?php echo esc_html( number_format_i18n( $all_stats['total']['views'] ?? 0 ) ); ?></span>
					<span class="wms-card__metric-label"><?php esc_html_e( 'Views', 'milner-stats' ); ?></span>
					<div class="wms-card__divider"></div>
					<div class="wms-card__visitor-row">
						<span class="wms-card__visitor-count"><?php echo esc_html( number_format_i18n( $all_stats['total']['visitors'] ?? 0 ) ); ?></span>
						<span class="wms-card__visitor-label"><?php esc_html_e( 'Visitors', 'milner-stats' ); ?></span>
					</div>
				</div>
			</div>

			<!-- Activity Chart (dual: views + visitors) -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Activity', 'milner-stats' ); ?></h2>
					<div class="wms-chart-controls">
						<button class="wms-btn wms-btn--active" data-range="24h"><?php esc_html_e( '24 Hours', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="7"><?php esc_html_e( '7 Days', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="30"><?php esc_html_e( '30 Days', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="365"><?php esc_html_e( '1 Year', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="1825"><?php esc_html_e( '5 Years', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="3650"><?php esc_html_e( '10 Years', 'milner-stats' ); ?></button>
						<button class="wms-btn" data-range="all"><?php esc_html_e( 'All Time', 'milner-stats' ); ?></button>
					</div>
				</div>
				<div class="wms-chart-legend">
					<span class="wms-chart-legend-item">
						<span class="wms-legend-dot wms-legend-dot--views"></span>
						<?php esc_html_e( 'Views', 'milner-stats' ); ?>
					</span>
					<span class="wms-chart-legend-item">
						<span class="wms-legend-dot wms-legend-dot--visitors"></span>
						<?php esc_html_e( 'Visitors', 'milner-stats' ); ?>
					</span>
				</div>
				<div class="wms-chart-wrapper">
					<canvas id="wms-activity-chart" aria-label="<?php esc_attr_e( 'Views and visitors over time', 'milner-stats' ); ?>"></canvas>
					<div class="wms-chart-loading" id="wms-chart-loading" aria-live="polite">
						<span class="wms-spinner"></span>
					</div>
				</div>
			</div>

			<!-- Top Posts Table -->
			<div class="wms-section">
				<div class="wms-section__header">
					<div class="wms-section__header-left">
						<h2><?php esc_html_e( 'Top Posts', 'milner-stats' ); ?></h2>
						<button
							id="wms-toggle-all-posts"
							class="wms-btn wms-btn--toggle"
							data-showing="10"
							aria-label="<?php esc_attr_e( 'Show all posts for this period', 'milner-stats' ); ?>"
						>
							<?php esc_html_e( 'Show All', 'milner-stats' ); ?>
						</button>
					</div>
					<div class="wms-period-tabs" role="tablist">
						<?php foreach ( $periods as $p ) : ?>
							<button
								class="wms-tab <?php echo 'day' === $p ? 'wms-tab--active' : ''; ?>"
								data-period="<?php echo esc_attr( $p ); ?>"
								role="tab"
								aria-selected="<?php echo 'day' === $p ? 'true' : 'false'; ?>"
							>
								<?php echo esc_html( self::period_label( $p ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>
				<div id="wms-top-posts" class="wms-table-wrapper">
					<div class="wms-table-loading" aria-live="polite">
						<span class="wms-spinner"></span>
						<span><?php esc_html_e( 'Loading…', 'milner-stats' ); ?></span>
					</div>
				</div>
			</div>

			<!-- Trending Posts -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2>🔥 <?php esc_html_e( 'Trending Now', 'milner-stats' ); ?></h2>
					<span class="wms-section__hint">
						<?php esc_html_e( 'Posts with unusually high views today vs. their 30-day average', 'milner-stats' ); ?>
					</span>
				</div>
				<div id="wms-trending-posts" class="wms-table-wrapper">
					<div class="wms-table-loading" aria-live="polite">
						<span class="wms-spinner"></span>
						<span><?php esc_html_e( 'Loading…', 'milner-stats' ); ?></span>
					</div>
				</div>
			</div>

			<!-- ═══════════════════════════════════════════════════════════════
			     INSIGHTS: Referrers, Search Terms, Outlinks
			     ═══════════════════════════════════════════════════════════ -->

			<!-- Referrers & Search Terms -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Referrers &amp; Search Terms', 'milner-stats' ); ?></h2>
					<div class="wms-period-tabs wms-insights-tabs" role="tablist" data-insights-section="referrers">
						<?php foreach ( $periods as $p ) : ?>
							<button
								class="wms-tab <?php echo 'day' === $p ? 'wms-tab--active' : ''; ?>"
								data-period="<?php echo esc_attr( $p ); ?>"
								role="tab"
								aria-selected="<?php echo 'day' === $p ? 'true' : 'false'; ?>"
							>
								<?php echo esc_html( self::period_label( $p ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>

				<!-- Referrer summary bar -->
				<div id="wms-referrer-summary" class="wms-insights-summary">
					<div class="wms-table-loading" aria-live="polite">
						<span class="wms-spinner"></span>
					</div>
				</div>

				<!-- Two-column: referrers + search terms -->
				<div class="wms-insights-cols">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-admin-links"></span>
							<?php esc_html_e( 'Top Referrers', 'milner-stats' ); ?>
						</h3>
						<div id="wms-referrers-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-search"></span>
							<?php esc_html_e( 'Search Terms', 'milner-stats' ); ?>
						</h3>
						<div id="wms-search-terms-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
				</div>
			</div>

			<!-- Outbound Links -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Outbound Links', 'milner-stats' ); ?></h2>
					<div class="wms-period-tabs wms-insights-tabs" role="tablist" data-insights-section="outlinks">
						<?php foreach ( $periods as $p ) : ?>
							<button
								class="wms-tab <?php echo 'day' === $p ? 'wms-tab--active' : ''; ?>"
								data-period="<?php echo esc_attr( $p ); ?>"
								role="tab"
								aria-selected="<?php echo 'day' === $p ? 'true' : 'false'; ?>"
							>
								<?php echo esc_html( self::period_label( $p ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="wms-insights-cols">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-external"></span>
							<?php esc_html_e( 'Top Links Clicked', 'milner-stats' ); ?>
						</h3>
						<div id="wms-outlinks-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-networking"></span>
							<?php esc_html_e( 'Top Domains Clicked', 'milner-stats' ); ?>
						</h3>
						<div id="wms-outlink-domains-list" class="wms-table-wrapper">
							<div class="wms-table-loading" aria-live="polite">
								<span class="wms-spinner"></span>
							</div>
						</div>
					</div>
				</div>
			</div>

		</div><!-- .wms-wrap -->
		<?php
	}

	// ── Per-post detail page ──────────────────────────────────────────────

	private function render_post_page( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Post not found.', 'milner-stats' ) . '</p></div>';
			return;
		}

		$counts           = WMS_Query::get_post_counts( $post_id );
		$referrers        = WMS_Referrer_Query::get_top_referrers_for_post( $post_id, 20 );
		$search_terms     = WMS_Referrer_Query::get_top_search_terms_for_post( $post_id, 20 );
		$internal_refs    = WMS_Referrer_Query::get_top_internal_referrers_for_post( $post_id, 20 );

		// Pre-fetch all chart datasets server-side
		$datasets = [
			'today' => WMS_Query::get_hourly_views_for_post( $post_id ),
			'week'  => WMS_Query::get_daily_views_for_post( $post_id, 7 ),
			'month' => WMS_Query::get_daily_views_for_post( $post_id, 30 ),
			'year'  => WMS_Query::get_monthly_views_for_post( $post_id, 365 ),
			'all'   => WMS_Query::get_monthly_views_for_post( $post_id, 0 ),
		];

		// Attach chart init AFTER Chart.js loads in the footer
		wp_add_inline_script( 'chartjs', '(function() {
			var datasets = ' . wp_json_encode( $datasets ) . ';
			var canvas   = document.getElementById("wms-post-chart");
			if (!canvas) return;
			var chart = null;
			function renderChart(key) {
				var rows   = datasets[key] || [];
				var labels = rows.map(function(r) { return r.label; });
				var views  = rows.map(function(r) { return r.views; });
				if (chart) {
					chart.data.labels           = labels;
					chart.data.datasets[0].data = views;
					chart.update();
				} else {
					chart = new Chart(canvas.getContext("2d"), {
						type: "bar",
						data: {
							labels: labels,
							datasets: [{
								label: "' . esc_js( __( 'Views', 'milner-stats' ) ) . '",
								data: views,
								backgroundColor: "rgba(34,113,177,0.18)",
								borderColor:     "rgba(34,113,177,0.7)",
								borderWidth: 1,
								borderRadius: 3
							}]
						},
						options: {
							responsive: true,
							maintainAspectRatio: false,
							animation: false,
							plugins: {
								legend: { display: false },
								tooltip: { callbacks: { label: function(c) { return c.parsed.y + " views"; } } }
							},
							scales: {
								x: { ticks: { maxTicksLimit: 12, font: { size: 11 } } },
								y: { beginAtZero: true, ticks: { precision: 0 } }
							}
						}
					});
				}
			}
			renderChart("all");
			var tabs = document.getElementById("wms-post-chart-tabs");
			if (tabs) {
				tabs.addEventListener("click", function(e) {
					var btn = e.target.closest("button[data-chart]");
					if (!btn) return;
					tabs.querySelectorAll(".wms-btn").forEach(function(b) { b.classList.remove("wms-btn--active"); });
					btn.classList.add("wms-btn--active");
					renderChart(btn.dataset.chart);
				});
			}
		})();', 'after' );

		$period_labels = [
			'day'   => __( 'Today',      'milner-stats' ),
			'week'  => __( 'This Week',  'milner-stats' ),
			'month' => __( 'This Month', 'milner-stats' ),
			'year'  => __( 'This Year',  'milner-stats' ),
			'total' => __( 'All Time',   'milner-stats' ),
		];

		$chart_tabs = [
			'today' => __( 'Today',      'milner-stats' ),
			'week'  => __( 'This Week',  'milner-stats' ),
			'month' => __( 'This Month', 'milner-stats' ),
			'year'  => __( 'This Year',  'milner-stats' ),
			'all'   => __( 'All Time',   'milner-stats' ),
		];

		$back_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		?>
		<div class="wrap wms-wrap">

			<div class="wms-post-breadcrumb">
				<a href="<?php echo esc_url( $back_url ); ?>">
					&larr; <?php esc_html_e( 'Milner Stats', 'milner-stats' ); ?>
				</a>
			</div>

			<h1 class="wms-heading" style="margin-top:8px;">
				<?php echo esc_html( get_the_title( $post ) ); ?>
			</h1>

			<p class="wms-post-actions">
				<a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'View post', 'milner-stats' ); ?> &nearr;
				</a>
				&nbsp;&middot;&nbsp;
				<a href="<?php echo esc_url( get_edit_post_link( $post_id ) ); ?>">
					<?php esc_html_e( 'Edit post', 'milner-stats' ); ?>
				</a>
			</p>

			<!-- Period breakdown cards -->
			<div class="wms-cards">
				<?php foreach ( $period_labels as $key => $label ) : ?>
					<div class="wms-card">
						<span class="wms-card__label"><?php echo esc_html( $label ); ?></span>
						<span class="wms-card__value"><?php echo esc_html( number_format_i18n( $counts[ $key ] ?? 0 ) ); ?></span>
						<span class="wms-card__metric-label"><?php esc_html_e( 'Views', 'milner-stats' ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<!-- Activity chart with period tabs -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Activity', 'milner-stats' ); ?></h2>
					<div class="wms-chart-controls" id="wms-post-chart-tabs">
						<?php foreach ( $chart_tabs as $key => $label ) : ?>
							<button
								class="wms-btn<?php echo 'all' === $key ? ' wms-btn--active' : ''; ?>"
								data-chart="<?php echo esc_attr( $key ); ?>"
							>
								<?php echo esc_html( $label ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				</div>
				<div class="wms-chart-wrapper">
					<canvas id="wms-post-chart"></canvas>
				</div>
			</div>

			<?php if ( ! empty( $referrers ) || ! empty( $search_terms ) || ! empty( $internal_refs ) ) : ?>
			<!-- Referrers & Search Terms for this post -->
			<div class="wms-section">
				<div class="wms-section__header">
					<h2><?php esc_html_e( 'Referrers &amp; Search Terms', 'milner-stats' ); ?></h2>
				</div>
				<div class="wms-insights-cols">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-admin-links"></span>
							<?php esc_html_e( 'Top Referrers', 'milner-stats' ); ?>
						</h3>
						<?php if ( ! empty( $referrers ) ) : ?>
							<table class="wms-referrer-table">
								<tbody>
								<?php foreach ( $referrers as $ref ) : ?>
									<tr>
										<td class="wms-referrer-table__host"><?php echo esc_html( $ref->referrer_host ); ?></td>
										<td class="wms-referrer-table__count"><?php echo esc_html( number_format_i18n( $ref->visits ) ); ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						<?php else : ?>
							<p class="wms-no-data"><?php esc_html_e( 'No referrer data for this post yet.', 'milner-stats' ); ?></p>
						<?php endif; ?>
					</div>
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-search"></span>
							<?php esc_html_e( 'Search Terms', 'milner-stats' ); ?>
						</h3>
						<?php if ( ! empty( $search_terms ) ) : ?>
							<table class="wms-referrer-table">
								<tbody>
								<?php foreach ( $search_terms as $term ) : ?>
									<tr>
										<td class="wms-referrer-table__host"><?php echo esc_html( $term->search_term ); ?></td>
										<td class="wms-referrer-table__count"><?php echo esc_html( number_format_i18n( $term->count ) ); ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						<?php else : ?>
							<p class="wms-no-data"><?php esc_html_e( 'No search term data for this post yet.', 'milner-stats' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<?php if ( ! empty( $internal_refs ) ) : ?>
				<div class="wms-insights-cols wms-insights-cols--single">
					<div class="wms-insights-col">
						<h3 class="wms-insights-col__title">
							<span class="dashicons dashicons-randomize"></span>
							<?php esc_html_e( 'Internal Links', 'milner-stats' ); ?>
						</h3>
						<table class="wms-referrer-table">
							<tbody>
							<?php foreach ( $internal_refs as $ref ) : ?>
								<tr>
									<td class="wms-referrer-table__host">
										<a href="<?php echo esc_url( home_url( $ref->referrer_path ) ); ?>" target="_blank" rel="noopener">
											<?php echo esc_html( $ref->referrer_path ); ?>
										</a>
									</td>
									<td class="wms-referrer-table__count"><?php echo esc_html( number_format_i18n( $ref->visits ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
				<?php endif; ?>
			</div>

			<?php endif; ?>

		</div>

		<style>
		.wms-post-breadcrumb { font-size: 13px; margin-bottom: 4px; }
		.wms-post-breadcrumb a { text-decoration: none; color: #2271b1; }
		.wms-post-breadcrumb a:hover { text-decoration: underline; }
		.wms-post-actions { font-size: 13px; color: #666; margin: 0 0 16px; }
		.wms-post-actions a { color: #2271b1; text-decoration: none; }
		.wms-post-actions a:hover { text-decoration: underline; }
		.wms-referrer-table { width: 100%; border-collapse: collapse; font-size: 13px; }
		.wms-referrer-table tr { border-bottom: 1px solid #f0f0f0; }
		.wms-referrer-table tr:last-child { border-bottom: none; }
		.wms-referrer-table__host { padding: 9px 8px 9px 16px; color: #1d2327; word-break: break-all; }
		.wms-referrer-table__count { padding: 9px 16px 9px 0; text-align: right; font-weight: 600; color: #2271b1; white-space: nowrap; }
		.wms-no-data { color: #888; font-style: italic; font-size: 13px; margin: 0; padding: 12px 16px; }
		</style>
		<?php
	}

	// ── Settings page ─────────────────────────────────────────────────────

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'milner-stats' ) );
		}

		// Save settings
		if ( isset( $_POST['wms_save_settings'] ) ) {
			check_admin_referer( 'wms_settings_save' );

			update_option( 'wms_skip_admin_views',   isset( $_POST['wms_skip_admin_views'] ) ? 1 : 0 );
			update_option( 'wms_track_post_types',   array_map( 'sanitize_key', (array) ( $_POST['wms_track_post_types'] ?? [] ) ) );
			update_option( 'wms_dedup_window',       absint( $_POST['wms_dedup_window'] ?? 30 ) );

			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Settings saved.', 'milner-stats' )
				. '</p></div>';
		}

		$skip_admin      = get_option( 'wms_skip_admin_views', 1 );
		$tracked_types   = get_option( 'wms_track_post_types', [ 'post', 'page' ] );
		$dedup_window    = get_option( 'wms_dedup_window', 30 );
		$all_post_types  = get_post_types( [ 'public' => true ], 'objects' );

		?>
		<div class="wrap wms-wrap">
			<h1><?php esc_html_e( 'Milner Stats — Settings', 'milner-stats' ); ?></h1>

			<form method="post" action="">
				<?php wp_nonce_field( 'wms_settings_save' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Skip Admin Views', 'milner-stats' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wms_skip_admin_views" value="1" <?php checked( $skip_admin, 1 ); ?>>
								<?php esc_html_e( "Don't count views from editors and administrators", 'milner-stats' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tracked Post Types', 'milner-stats' ); ?></th>
						<td>
							<?php foreach ( $all_post_types as $pt ) : ?>
								<label style="display:block;margin-bottom:6px">
									<input type="checkbox"
										name="wms_track_post_types[]"
										value="<?php echo esc_attr( $pt->name ); ?>"
										<?php checked( in_array( $pt->name, (array) $tracked_types, true ) ); ?>>
									<?php echo esc_html( $pt->label ); ?>
									<code style="font-size:11px;opacity:.6">(<?php echo esc_html( $pt->name ); ?>)</code>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Deduplication Window', 'milner-stats' ); ?></th>
						<td>
							<input type="number" name="wms_dedup_window"
								value="<?php echo esc_attr( $dedup_window ); ?>"
								min="5" max="1440" step="5" style="width:80px">
							<?php esc_html_e( 'minutes', 'milner-stats' ); ?>
							<p class="description">
								<?php esc_html_e( 'Minimum time before the same visitor counts as a new view.', 'milner-stats' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" name="wms_save_settings" class="button button-primary">
						<?php esc_html_e( 'Save Settings', 'milner-stats' ); ?>
					</button>
				</p>
			</form>

		</div>
		<?php
	}

	// ── Diagnostics page ─────────────────────────────────────────────────

	public function render_diagnostics_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'milner-stats' ) );
		}

		global $wpdb;

		// ── Action: Re-run Setup ──────────────────────────────────────────────
		if ( isset( $_GET['wms_rerun_setup'] ) && check_admin_referer( 'wms_rerun_setup' ) ) {
			WMS_Activator::activate();
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Setup re-run. Tables created/updated.', 'milner-stats' )
				. '</p></div>';
		}

		// ── Action: Insert Test External Referrer ─────────────────────────────
		if ( isset( $_GET['wms_test_referrer'] ) && check_admin_referer( 'wms_test_referrer' ) ) {
			$ref_table = $wpdb->prefix . WMS_REFERRERS_TABLE;
			$views_table = $wpdb->prefix . WMS_TABLE_NAME;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$first_post_id = (int) $wpdb->get_var( "SELECT post_id FROM {$views_table} ORDER BY id DESC LIMIT 1" );
			if ( $first_post_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test action, intentionally direct.
				$wpdb->insert( $ref_table, [
					'post_id'       => $first_post_id,
					'viewed_at'     => current_time( 'mysql', true ),
					'referrer_url'  => 'https://example.com/test-page',
					'referrer_host' => 'example.com',
					'search_term'   => '',
				], [ '%d', '%s', '%s', '%s', '%s' ] );
				echo '<div class="notice notice-success is-dismissible"><p>'
					. esc_html__( 'Test external referrer inserted.', 'milner-stats' )
					. '</p></div>';
			} else {
				echo '<div class="notice notice-warning is-dismissible"><p>'
					. esc_html__( 'No views found to attach a test referrer to. Visit a tracked post first.', 'milner-stats' )
					. '</p></div>';
			}
		}

		// ── Action: Insert Test Internal Referrer ─────────────────────────────
		if ( isset( $_GET['wms_test_internal_ref'] ) && check_admin_referer( 'wms_test_internal_ref' ) ) {
			$int_table   = $wpdb->prefix . WMS_INTERNAL_REFS_TABLE;
			$views_table = $wpdb->prefix . WMS_TABLE_NAME;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$first_post_id = (int) $wpdb->get_var( "SELECT post_id FROM {$views_table} ORDER BY id DESC LIMIT 1" );
			if ( $first_post_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test action, intentionally direct.
				$wpdb->insert( $int_table, [
					'view_id'       => 0,
					'post_id'       => $first_post_id,
					'viewed_at'     => current_time( 'mysql', true ),
					'referrer_url'  => home_url( '/' ),
					'referrer_path' => '/',
				], [ '%d', '%d', '%s', '%s', '%s' ] );
				echo '<div class="notice notice-success is-dismissible"><p>'
					. esc_html__( 'Test internal referrer inserted.', 'milner-stats' )
					. '</p></div>';
			} else {
				echo '<div class="notice notice-warning is-dismissible"><p>'
					. esc_html__( 'No views found to attach a test referrer to. Visit a tracked post first.', 'milner-stats' )
					. '</p></div>';
			}
		}

		// ── Action: Fix Historical Visitor Counts ─────────────────────────────
		if ( isset( $_GET['wms_fix_visitors'] ) && check_admin_referer( 'wms_fix_visitors' ) ) {
			$result = self::run_visitor_migration();
			if ( is_wp_error( $result ) ) {
				echo '<div class="notice notice-error is-dismissible"><p>'
					. esc_html( $result->get_error_message() )
					. '</p></div>';
			} else {
				echo '<div class="notice notice-success is-dismissible"><p>'
					. sprintf(
						/* translators: %d: number of rows updated */
						esc_html__( 'Done. %d rows updated.', 'milner-stats' ),
						absint( $result )
					)
					. '</p></div>';
			}
		}

		// ── Table health check ────────────────────────────────────────────────
		$tables_info = [];
		$check_tables = [
			WMS_TABLE_NAME          => 'Page Views',
			WMS_REFERRERS_TABLE     => 'External Referrers',
			WMS_INTERNAL_REFS_TABLE => 'Internal Referrers',
			WMS_OUTLINKS_TABLE      => 'Outbound Links',
		];
		foreach ( $check_tables as $table_suffix => $label ) {
			$full   = $wpdb->prefix . $table_suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off diagnostic query; caching not appropriate.
			$exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $full ) ) === $full;
			$count  = $exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$full}`" ) : null; // phpcs:ignore
			$tables_info[] = [ 'label' => $label, 'table' => $full, 'exists' => $exists, 'count' => $count ];
		}

		// ── Last 5 external referrers ─────────────────────────────────────────
		$refs_table = $wpdb->prefix . WMS_REFERRERS_TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic query; caching not appropriate.
		$refs_exist  = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $refs_table ) ) === $refs_table;
		$recent_refs = [];
		if ( $refs_exist ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$recent_refs = $wpdb->get_results( "SELECT referrer_host, search_term, viewed_at FROM `{$refs_table}` ORDER BY id DESC LIMIT 5" );
		}

		// ── Last N internal referrers ─────────────────────────────────────────
		$int_refs_table = $wpdb->prefix . WMS_INTERNAL_REFS_TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic query; caching not appropriate.
		$int_refs_exist        = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $int_refs_table ) ) === $int_refs_table;
		$recent_int_refs       = [];
		$allowed_int_ref_limits = [ 10, 25, 50 ];
		$int_refs_limit        = isset( $_GET['wms_int_refs_limit'] ) ? (int) $_GET['wms_int_refs_limit'] : 10; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only preference, no state change.
		if ( ! in_array( $int_refs_limit, $allowed_int_ref_limits, true ) ) {
			$int_refs_limit = 10;
		}
		if ( $int_refs_exist ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$recent_int_refs = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, referrer_path, viewed_at FROM `{$int_refs_table}` ORDER BY id DESC LIMIT %d", $int_refs_limit ) );
		}

		// ── User agents (last 24h) ────────────────────────────────────────────
		$views_table = $wpdb->prefix . WMS_TABLE_NAME;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- diagnostic query, intentionally direct; $views_table is $wpdb->prefix + plugin constant.
		$recent_uas = $wpdb->get_results(
			"SELECT user_agent, COUNT(*) as cnt
			 FROM {$views_table}
			 WHERE viewed_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
			   AND user_agent != ''
			 GROUP BY user_agent
			 ORDER BY cnt DESC
			 LIMIT 15"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap wms-wrap">
			<h1><?php esc_html_e( 'Milner Stats — Diagnostics', 'milner-stats' ); ?></h1>

			<h2><?php esc_html_e( 'Database Tables', 'milner-stats' ); ?></h2>
			<table class="widefat striped" style="max-width:650px;margin-bottom:16px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Table', 'milner-stats' ); ?></th>
						<th><?php esc_html_e( 'Status', 'milner-stats' ); ?></th>
						<th><?php esc_html_e( 'Rows', 'milner-stats' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $tables_info as $t ) : ?>
					<tr>
						<td><code><?php echo esc_html( $t['table'] ); ?></code><br>
							<small><?php echo esc_html( $t['label'] ); ?></small>
						</td>
						<td>
							<?php if ( $t['exists'] ) : ?>
								<span style="color:#00a32a">&#x2714; <?php esc_html_e( 'Exists', 'milner-stats' ); ?></span>
							<?php else : ?>
								<span style="color:#d63638">&#x2718; <?php esc_html_e( 'MISSING — click "Re-run Setup" below', 'milner-stats' ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<?php echo $t['exists'] ? esc_html( number_format_i18n( $t['count'] ) ) : '—'; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $refs_exist ) : ?>
				<h3 style="font-size:14px;margin-bottom:6px"><?php esc_html_e( 'Last 5 External Referrer Records', 'milner-stats' ); ?></h3>
				<?php if ( $recent_refs ) : ?>
					<table class="widefat striped" style="max-width:650px;margin-bottom:16px">
						<thead><tr>
							<th><?php esc_html_e( 'Referrer Host', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Search Term', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Viewed At (UTC)', 'milner-stats' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $recent_refs as $r ) : ?>
							<tr>
								<td><?php echo esc_html( $r->referrer_host ); ?></td>
								<td><?php echo esc_html( $r->search_term ?: '—' ); ?></td>
								<td><?php echo esc_html( $r->viewed_at ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php else : ?>
					<p style="color:#666;font-style:italic"><?php esc_html_e( 'No referrer records yet.', 'milner-stats' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $int_refs_exist ) : ?>
				<div style="display:flex;align-items:baseline;gap:12px;margin-bottom:6px">
					<h3 style="font-size:14px;margin:0">
						<?php
						printf(
							/* translators: %d: number of records shown */
							esc_html__( 'Last %d Internal Referrer Records', 'milner-stats' ),
							absint( $int_refs_limit )
						);
						?>
					</h3>
					<form method="get" style="margin:0">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG . '-diagnostics' ); ?>">
						<select name="wms_int_refs_limit" onchange="this.form.submit()" style="font-size:12px">
							<?php foreach ( $allowed_int_ref_limits as $limit_opt ) : ?>
								<option value="<?php echo esc_attr( $limit_opt ); ?>"<?php selected( $int_refs_limit, $limit_opt ); ?>>
									<?php echo esc_html( $limit_opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</form>
				</div>
				<?php if ( $recent_int_refs ) : ?>
					<table class="widefat striped" style="max-width:650px;margin-bottom:16px">
						<thead><tr>
							<th><?php esc_html_e( 'Post ID', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Referrer Path', 'milner-stats' ); ?></th>
							<th><?php esc_html_e( 'Viewed At (UTC)', 'milner-stats' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $recent_int_refs as $r ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=milner-stats&post_id=' . absint( $r->post_id ) ) ); ?>">
										<?php echo esc_html( $r->post_id ); ?>
									</a>
								</td>
								<td><?php echo esc_html( $r->referrer_path ); ?></td>
								<td><?php echo esc_html( $r->viewed_at ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php else : ?>
					<p style="color:#666;font-style:italic"><?php esc_html_e( 'No internal referrer records yet.', 'milner-stats' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $recent_uas ) : ?>
				<h3 style="font-size:14px;margin:16px 0 6px"><?php esc_html_e( 'User Agents (Last 24h, recorded views only)', 'milner-stats' ); ?></h3>
				<table class="widefat striped" style="max-width:750px;margin-bottom:16px">
					<thead><tr>
						<th><?php esc_html_e( 'User Agent', 'milner-stats' ); ?></th>
						<th style="width:60px;text-align:right"><?php esc_html_e( 'Views', 'milner-stats' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $recent_uas as $ua_row ) : ?>
						<tr>
							<td style="font-size:11px;word-break:break-all"><?php echo esc_html( $ua_row->user_agent ); ?></td>
							<td style="text-align:right;font-weight:600"><?php echo esc_html( number_format_i18n( $ua_row->cnt ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_rerun_setup=1&_wpnonce=' . wp_create_nonce( 'wms_rerun_setup' ) ) ); ?>"
				   class="button button-primary">
					<?php esc_html_e( 'Re-run Setup (create missing tables)', 'milner-stats' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_test_referrer=1&_wpnonce=' . wp_create_nonce( 'wms_test_referrer' ) ) ); ?>"
				   class="button">
					<?php esc_html_e( 'Insert Test External Referrer', 'milner-stats' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_test_internal_ref=1&_wpnonce=' . wp_create_nonce( 'wms_test_internal_ref' ) ) ); ?>"
				   class="button">
					<?php esc_html_e( 'Insert Test Internal Referrer', 'milner-stats' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-diagnostics&wms_fix_visitors=1&_wpnonce=' . wp_create_nonce( 'wms_fix_visitors' ) ) ); ?>"
				   class="button"
				   onclick="return confirm('<?php echo esc_js( __( 'This will recompute all historical visitor data to fix the pre-v1.1.0 counting bug. It may take a few seconds on large datasets. Continue?', 'milner-stats' ) ); ?>')">
					<?php esc_html_e( 'Fix Historical Visitor Counts', 'milner-stats' ); ?>
				</a>
			</p>

			<div style="background:#f9f9f9;border:1px solid #ddd;border-radius:6px;padding:14px 16px;margin-top:16px;font-size:13px;line-height:1.6">
				<strong><?php esc_html_e( 'How referrer tracking works', 'milner-stats' ); ?></strong>
				<p style="margin:6px 0 0"><?php esc_html_e( 'External referrers are recorded when a visitor arrives from another website. Internal referrers are recorded when a visitor navigates from one page on your site to another.', 'milner-stats' ); ?></p>
				<p style="margin:4px 0 0"><?php esc_html_e( 'Direct traffic (typing the URL, bookmarks, emails) has no referrer by design — this is how browsers work.', 'milner-stats' ); ?></p>
				<p style="margin:4px 0 0;color:#888"><?php esc_html_e( 'Note: Google and most major search engines hide search terms for privacy reasons. You will see "google.com" as a referrer domain but the search term may be empty.', 'milner-stats' ); ?></p>
			</div>

			<p style="color:#666;font-size:12px;margin-top:10px">
				<?php esc_html_e( 'Plugin version:', 'milner-stats' ); ?> <?php echo esc_html( WMS_VERSION ); ?>
				| <?php esc_html_e( 'DB schema version:', 'milner-stats' ); ?> <?php echo esc_html( get_option( 'wms_db_version', 'none' ) ); ?>
			</p>
		</div>
		<?php
	}

	// ── Static helpers ────────────────────────────────────────────────────

	/**
	 * Recompute is_new_visitor for all historical rows.
	 *
	 * The pre-v1.1.0 bug scoped "new visitor" per post instead of per site,
	 * so almost every row had is_new_visitor = 1. This migration corrects that
	 * by marking only the earliest view per (ip_hash, local calendar-day) as 1.
	 *
	 * Strategy (two-pass, no temp table needed):
	 *   1. Reset every row to is_new_visitor = 0.
	 *   2. Set is_new_visitor = 1 on the MIN(id) per (ip_hash, day).
	 *
	 * Uses the site timezone for day boundaries so "day" matches the dashboard.
	 *
	 * @return int|WP_Error  Number of rows updated (step 2), or WP_Error on failure.
	 */
	public static function run_visitor_migration() {
		global $wpdb;
		$table  = $wpdb->prefix . WMS_TABLE_NAME;

		// Derive site UTC offset for CONVERT_TZ (same logic as WMS_Insights)
		$tz             = wp_timezone();
		$now_local      = new \DateTimeImmutable( 'now', $tz );
		$offset_seconds = $now_local->getOffset();
		$sign           = $offset_seconds >= 0 ? '+' : '-';
		$abs            = abs( $offset_seconds );
		$tz_off         = sprintf( '%s%02d:%02d', $sign, (int) floor( $abs / 3600 ), (int) ( ( $abs % 3600 ) / 60 ) );

		// Step 1: reset all rows to 0
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$reset = $wpdb->query( "UPDATE {$table} SET is_new_visitor = 0" );
		if ( false === $reset ) {
			return new \WP_Error( 'migration_failed', $wpdb->last_error );
		}

		// Step 2: mark the first view of each ip_hash per local calendar-day as 1.
		// We find the MIN(id) per (ip_hash, local-day) via a subquery, then UPDATE.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- migration query, intentionally direct.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- migration query, intentionally direct; $table is $wpdb->prefix + plugin constant.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} v
				 INNER JOIN (
				     SELECT MIN(id) AS first_id
				     FROM   {$table}
				     GROUP  BY ip_hash, DATE( CONVERT_TZ(viewed_at, '+00:00', %s) )
				 ) AS first_views ON v.id = first_views.first_id
				 SET v.is_new_visitor = 1",
				$tz_off
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $updated ) {
			return new \WP_Error( 'migration_failed', $wpdb->last_error );
		}

		// Flush stats cache so the dashboard reflects the corrected numbers immediately
		wp_cache_flush_group( 'wms_stats' );

		return $updated;
	}

	public static function period_label( string $period ): string {
		$labels = [
			'day'   => __( 'Today', 'milner-stats' ),
			'week'  => __( 'This Week', 'milner-stats' ),
			'month' => __( 'This Month', 'milner-stats' ),
			'year'  => __( 'This Year', 'milner-stats' ),
		];
		return $labels[ $period ] ?? ucfirst( $period );
	}
}
