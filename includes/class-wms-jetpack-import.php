<?php
/**
 * Historical stats import — two modes:
 *
 *  1. Per-post stats  — a browser console script (generated here, pre-filled
 *     with your post IDs) collects per-post daily view counts from the
 *     WordPress.com stats API using your existing browser session, then outputs
 *     a JSON blob you paste back into this page to import.
 *
 *  2. Site-wide totals — upload the Jetpack stats JSON export for a year-by-year
 *     traffic overview (no per-post breakdown; shown here only).
 *
 * Per-post rows are tagged ip_hash = 'jpimport' so the process is idempotent —
 * posts already imported are skipped automatically.
 *
 * @package Milner_Stats
 */

defined( 'ABSPATH' ) || exit;

class WMS_Jetpack_Import {

	const MENU_SLUG   = 'wms-jetpack-import';
	const IMPORT_MARK = 'jpimport';            // ip_hash on synthetic per-post rows
	const OPTION_KEY  = 'wms_jetpack_history'; // wp_options key for site-wide daily totals

	// ── Boot ─────────────────────────────────────────────────────────────────

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'add_menu' ] );
		add_action( 'admin_post_wms_jp_import_file',   [ __CLASS__, 'handle_file_upload' ] );
		add_action( 'admin_post_wms_jp_clear_history', [ __CLASS__, 'handle_clear_history' ] );
		add_action( 'wp_ajax_wms_jp_import_script_data', [ __CLASS__, 'ajax_import_script_data' ] );
		add_action( 'wp_ajax_wms_jp_clear_import',       [ __CLASS__, 'ajax_clear_import' ] );
	}

	public static function add_menu(): void {
		add_submenu_page(
			'milner-stats',
			__( 'Import Jetpack Stats', 'milner-stats' ),
			__( 'Import Jetpack Data', 'milner-stats' ),
			'manage_options',
			self::MENU_SLUG,
			[ __CLASS__, 'render_page' ]
		);
	}

	// ── Admin page ────────────────────────────────────────────────────────────

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'milner-stats' ) );
		}

		global $wpdb;
		$views_table    = $wpdb->prefix . WMS_TABLE_NAME;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- admin display count; $views_table is $wpdb->prefix + plugin constant.
		$imported_count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM `{$views_table}` WHERE ip_hash = %s", self::IMPORT_MARK )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$history     = get_option( self::OPTION_KEY, [] );
		$has_history = ! empty( $history );

		// Status messages from form redirects
		$message  = '';
		$msg_type = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display param
		$status = isset( $_GET['wms_import'] ) ? sanitize_key( $_GET['wms_import'] ) : '';
		if ( 'imported' === $status ) {
			$message  = __( 'Historical stats imported successfully.', 'milner-stats' );
			$msg_type = 'success';
		} elseif ( 'cleared' === $status ) {
			$message  = __( 'Historical stats cleared.', 'milner-stats' );
			$msg_type = 'success';
		} elseif ( 'error' === $status ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$message  = urldecode( sanitize_text_field( wp_unslash( $_GET['wms_msg'] ?? '' ) ) );
			$msg_type = 'error';
		}

		// Build post list and the console script up-front
		$site_id = class_exists( 'Jetpack_Options' ) ? (string) Jetpack_Options::get_option( 'id' ) : '3332322';
		$tracked = (array) get_option( 'wms_track_post_types', [ 'post', 'page' ] );
		$post_ids = get_posts( [
			'post_type'      => $tracked,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );

		$nonce = wp_create_nonce( 'wms_jp_import' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Import Historical Jetpack Stats', 'milner-stats' ); ?></h1>
			<div style="max-width:800px">

			<?php if ( $message ) : ?>
			<div class="notice notice-<?php echo esc_attr( $msg_type ); ?> is-dismissible" style="margin:12px 0">
				<p><?php echo esc_html( $message ); ?></p>
			</div>
			<?php endif; ?>

			<?php // ── Section 1: Per-post stats via DOM scraper ── ?>
			<h2 style="margin-top:8px"><?php esc_html_e( 'Import Per-Post Stats', 'milner-stats' ); ?></h2>

			<?php if ( $imported_count > 0 ) : ?>
			<div style="background:#d4edda;border:1px solid #c3e6cb;border-radius:6px;padding:12px 16px;margin-bottom:16px;font-size:13px">
				<?php
				printf(
					/* translators: %s: formatted row count */
					esc_html__( '%s per-post view rows already imported.', 'milner-stats' ),
					'<strong>' . esc_html( number_format_i18n( $imported_count ) ) . '</strong>'
				);
				?>
				&nbsp;
				<a href="#" id="wms-jp-clear-link" style="color:#d63638">
					<?php esc_html_e( 'Clear all imported rows', 'milner-stats' ); ?>
				</a>
			</div>
			<?php endif; ?>

			<div style="background:#e8f4fd;border:1px solid #bee5eb;border-radius:6px;padding:14px 16px;margin-bottom:16px;font-size:13px;line-height:1.7">
				<strong><?php esc_html_e( 'How this works:', 'milner-stats' ); ?></strong>
				<ol style="margin:8px 0 0 18px">
					<li><?php esc_html_e( 'Copy the Page Scraper script below.', 'milner-stats' ); ?></li>
					<li><?php esc_html_e( 'For each post in the list, open wordpress.com/stats/post/{ID}/jeffmilner.com, open the browser console (F12 → Console), paste and run the scraper. It saves data to localStorage and prints how many posts collected so far.', 'milner-stats' ); ?></li>
					<li><?php esc_html_e( 'After scraping all the posts you want, copy the Export script, run it in the console, and copy the line starting with WMS_EXPORT:', 'milner-stats' ); ?></li>
					<li><?php esc_html_e( 'Paste that output into the box below and click Import.', 'milner-stats' ); ?></li>
				</ol>
				<p style="margin:8px 0 0;color:#666">
					<?php esc_html_e( 'Data is saved in browser localStorage so you can collect posts across multiple sessions. Focus on posts that had significant traffic — skip posts you know had few or no views.', 'milner-stats' ); ?>
				</p>
			</div>

			<?php
			// ── Page scraper script (run once per post stats page) ──
			$scraper_script = <<<'SCRAPER'
(function() {
  var m = location.pathname.match(/\/stats\/post\/(\d+)\//);
  if (!m) { console.log('WMS: not on a post stats page'); return; }
  var postId = m[1];
  var table = document.querySelector('table');
  if (!table) { console.log('WMS: no table found on this page'); return; }
  var rows = table.querySelectorAll('tr');
  if (rows.length < 2) { console.log('WMS: table empty'); return; }
  var months = ['01','02','03','04','05','06','07','08','09','10','11','12'];
  var data = [];
  for (var i = 1; i < rows.length; i++) {
    var cells = rows[i].querySelectorAll('th,td');
    if (cells.length < 13) continue;
    var year = cells[0].textContent.trim();
    if (!/^\d{4}$/.test(year)) continue;
    for (var mo = 0; mo < 12; mo++) {
      var v = parseInt(cells[mo + 1].textContent.trim(), 10);
      if (v > 0) data.push([year + '-' + months[mo] + '-15', v]);
    }
  }
  var stored = JSON.parse(localStorage.getItem('wms_scrape') || '{}');
  if (data.length) {
    stored[postId] = data;
    localStorage.setItem('wms_scrape', JSON.stringify(stored));
    console.log('WMS: saved post ' + postId + ' — ' + data.length + ' months of data. Total posts collected: ' + Object.keys(stored).length);
  } else {
    console.log('WMS: post ' + postId + ' has no view data, skipping.');
  }
})();
SCRAPER;

			// ── Export script (run once when all pages scraped) ──
			$export_script = sprintf(
				"(function() {\n" .
				"  var d = JSON.parse(localStorage.getItem('wms_scrape') || '{}');\n" .
				"  var n = Object.keys(d).length;\n" .
				"  if (!n) { console.log('WMS: nothing collected yet'); return; }\n" .
				"  console.log('WMS: exporting ' + n + ' posts');\n" .
				"  console.log('WMS_EXPORT:' + JSON.stringify({siteId:'%s',posts:d}));\n" .
				"})();",
				esc_js( $site_id )
			);

			// ── Tampermonkey userscript (fully automated) ──
			$post_ids_json       = wp_json_encode( array_values( (array) $post_ids ) );
			$tampermonkey_script = str_replace(
				'__WMS_POST_IDS__',
				$post_ids_json,
				<<<'TMSCRIPT'
// ==UserScript==
// @name         WMS Stats Scraper
// @namespace    https://jeffmilner.com
// @version      1.0
// @description  Auto-scrapes Jetpack post stats pages for WMS import
// @match        https://wordpress.com/stats/post/*/jeffmilner.com
// @grant        none
// @run-at       document-idle
// ==/UserScript==
(function() {
  var POST_IDS = __WMS_POST_IDS__;
  var SCRAPE_KEY = 'wms_scrape';
  var DELAY_MS   = 1500;
  var TIMEOUT_MS = 20000;

  var m = location.pathname.match(/\/stats\/post\/(\d+)\//);
  if (!m) return;
  var postId = m[1];

  var elapsed = 0;
  var timer = setInterval(function() {
    elapsed += 500;
    var table = document.querySelector('table');
    var rows  = table ? table.querySelectorAll('tr') : [];
    if (rows.length > 1) {
      clearInterval(timer);
      scrape(postId, table);
      return;
    }
    if (elapsed >= TIMEOUT_MS) {
      clearInterval(timer);
      console.log('WMS: timeout on post ' + postId + ', skipping');
      goNext(postId);
    }
  }, 500);

  function scrape(postId, table) {
    var rows   = table.querySelectorAll('tr');
    var months = ['01','02','03','04','05','06','07','08','09','10','11','12'];
    var data   = [];
    for (var i = 1; i < rows.length; i++) {
      var cells = rows[i].querySelectorAll('th,td');
      if (cells.length < 13) continue;
      var year = cells[0].textContent.trim();
      if (!/^\d{4}$/.test(year)) continue;
      for (var mo = 0; mo < 12; mo++) {
        var v = parseInt(cells[mo + 1].textContent.trim(), 10);
        if (v > 0) data.push([year + '-' + months[mo] + '-15', v]);
      }
    }
    var stored = JSON.parse(localStorage.getItem(SCRAPE_KEY) || '{}');
    stored[postId] = data;
    localStorage.setItem(SCRAPE_KEY, JSON.stringify(stored));
    var total = Object.keys(stored).length;
    var remaining = POST_IDS.filter(function(id) {
      return !stored[String(id)] && stored[String(id)] !== [];
    }).length;
    console.log('WMS: saved post ' + postId + ' (' + data.length + ' months). ' + total + ' done, ~' + remaining + ' remaining.');
    goNext(postId);
  }

  function goNext(currentId) {
    var stored = JSON.parse(localStorage.getItem(SCRAPE_KEY) || '{}');
    var next = null;
    for (var i = 0; i < POST_IDS.length; i++) {
      if (!stored.hasOwnProperty(String(POST_IDS[i]))) { next = POST_IDS[i]; break; }
    }
    if (!next) {
      console.log('WMS: ALL POSTS SCRAPED. Go back to the import page and run the export script.');
      return;
    }
    setTimeout(function() {
      window.location.href = 'https://wordpress.com/stats/post/' + next + '/jeffmilner.com';
    }, DELAY_MS);
  }
})();
TMSCRIPT
			);
			?>

			<div style="margin-bottom:4px;font-weight:600;font-size:13px">
				<?php esc_html_e( 'Step 1a — Page Scraper (run this on each post stats page)', 'milner-stats' ); ?>
			</div>
			<div style="position:relative;margin-bottom:16px">
				<textarea id="wms-script-out" readonly
					style="width:100%;height:130px;font-family:monospace;font-size:11px;resize:vertical;background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:8px"
					><?php echo esc_textarea( $scraper_script ); ?></textarea>
				<button id="wms-copy-script" class="button"
					style="position:absolute;top:6px;right:6px;font-size:11px">
					<?php esc_html_e( 'Copy', 'milner-stats' ); ?>
				</button>
			</div>

			<div style="margin-bottom:4px;font-weight:600;font-size:13px">
				<?php esc_html_e( 'Step 1b — Export (run this once when done scraping)', 'milner-stats' ); ?>
			</div>
			<div style="position:relative;margin-bottom:16px">
				<textarea id="wms-export-script" readonly
					style="width:100%;height:60px;font-family:monospace;font-size:11px;resize:vertical;background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:8px"
					><?php echo esc_textarea( $export_script ); ?></textarea>
				<button id="wms-copy-export" class="button"
					style="position:absolute;top:6px;right:6px;font-size:11px">
					<?php esc_html_e( 'Copy', 'milner-stats' ); ?>
				</button>
			</div>

			<hr style="margin:24px 0 20px;border:none;border-top:1px solid #ddd">
			<h3 style="font-size:14px;margin:0 0 8px"><?php esc_html_e( 'Faster option: Tampermonkey (fully automated)', 'milner-stats' ); ?></h3>
			<p style="font-size:13px;color:#555;margin:0 0 10px">
				<?php esc_html_e( 'Install the free Tampermonkey browser extension, create a new script with the code below, then navigate to any post stats page and let it run — it scrapes and advances automatically until all posts are done.', 'milner-stats' ); ?>
				<a href="https://www.tampermonkey.net/" target="_blank" style="margin-left:6px">tampermonkey.net &#8599;</a>
			</p>
			<div style="position:relative;margin-bottom:8px">
				<textarea id="wms-tm-script" readonly
					style="width:100%;height:180px;font-family:monospace;font-size:11px;resize:vertical;background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:8px"
					><?php echo esc_textarea( $tampermonkey_script ); ?></textarea>
				<button id="wms-copy-tm" class="button"
					style="position:absolute;top:6px;right:6px;font-size:11px">
					<?php esc_html_e( 'Copy', 'milner-stats' ); ?>
				</button>
			</div>
			<p style="font-size:12px;color:#888;margin:0 0 20px">
				<?php esc_html_e( 'It respects already-collected posts in localStorage so it is safe to stop and resume. When the console says ALL POSTS SCRAPED, run the export script above and proceed to Step 2.', 'milner-stats' ); ?>
			</p>

			<?php if ( ! empty( $post_ids ) ) : ?>
			<details style="margin-bottom:16px;font-size:13px">
				<summary style="cursor:pointer;font-weight:600">
					<?php
					// translators: %d is the number of posts to scrape.
					printf( esc_html__( 'Post ID list (%d posts to scrape)', 'milner-stats' ), count( (array) $post_ids ) );
					?>
				</summary>
				<div style="margin-top:8px;max-height:200px;overflow-y:auto;background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:8px;font-family:monospace;font-size:11px;line-height:1.8">
					<?php foreach ( (array) $post_ids as $pid ) : ?>
					<div>
						<a href="https://wordpress.com/stats/post/<?php echo esc_attr( $pid ); ?>/jeffmilner.com"
							target="_blank" style="text-decoration:none">
							[<?php echo esc_html( $pid ); ?>] <?php echo esc_html( get_the_title( $pid ) ); ?> &#8599;
						</a>
					</div>
					<?php endforeach; ?>
				</div>
			</details>
			<?php endif; ?>

			<div style="margin-bottom:4px;font-weight:600;font-size:13px">
				<?php esc_html_e( 'Step 2 — Paste the WMS_EXPORT output here and import', 'milner-stats' ); ?>
			</div>
			<textarea id="wms-paste-data"
				style="width:100%;height:100px;font-family:monospace;font-size:11px;resize:vertical;border:1px solid #ddd;border-radius:4px;padding:8px"
				placeholder="<?php esc_attr_e( 'Paste the JSON output from the browser console here…', 'milner-stats' ); ?>"></textarea>

			<p style="margin-top:8px;display:flex;gap:8px;align-items:center">
				<button id="wms-jp-import-data" class="button button-primary">
					<?php esc_html_e( 'Import Pasted Data', 'milner-stats' ); ?>
				</button>
				<span id="wms-import-status" style="font-size:13px;color:#555"></span>
			</p>
			<div id="wms-import-log"
				style="display:none;background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:10px 12px;
				       max-height:240px;overflow-y:auto;font-size:12px;font-family:monospace;line-height:1.6;
				       white-space:pre-wrap;margin-top:8px"></div>

			<?php
			$interceptor_script = <<<'DIAG'
(function() {
  if (window._wmsHooked) { console.log('WMS: already installed — call _wmsCaptures()'); return; }
  window._wmsHooked = true;
  var cap = [];
  var orig = window.fetch;
  window.fetch = function() {
    var req = arguments[0];
    var url = (typeof req === 'string') ? req : (req && req.url) ? req.url : String(req);
    var p = orig.apply(this, arguments);
    p.then(function(r) {
      var c = r.clone();
      c.text().then(function(b) {
        cap.push({ url: url, status: r.status, snippet: b.substring(0, 300) });
        if (url.indexOf('stat') !== -1) { console.log('WMS:', r.status, url); }
      }).catch(function(){});
    }).catch(function(){});
    return p;
  };
  window._wmsCaptures = function() {
    var s = cap.filter(function(c) { return c.url.indexOf('stat') !== -1; });
    console.log(JSON.stringify(s, null, 2));
  };
  window._wmsAll = function() { console.log(JSON.stringify(cap.map(function(c){return {url:c.url,status:c.status};}), null, 2)); };
  console.log('WMS: interceptor ready. Now navigate to the post stats page, wait for it to load, then run _wmsCaptures()');
})();
DIAG;
			?>

			<details style="margin-top:16px;margin-bottom:0">
				<summary style="cursor:pointer;font-size:13px;color:#888;user-select:none">
					&#9654; <?php esc_html_e( 'Diagnostic — find what endpoint Calypso uses', 'milner-stats' ); ?>
				</summary>
				<div style="margin-top:10px;font-size:13px;line-height:1.7;color:#555">
					<p style="margin:0 0 8px">
						<?php esc_html_e( 'Run this in the browser console while already on wordpress.com/stats/jeffmilner.com (before navigating to a post). Then navigate to a post stats page, wait for it to load, and run _wmsCaptures() to see exactly what URLs Calypso fetched. Share those URLs so the collection script can be updated to use them.', 'milner-stats' ); ?>
					</p>
					<div style="position:relative">
						<textarea id="wms-interceptor-out" readonly
							style="width:100%;height:130px;font-family:monospace;font-size:11px;resize:vertical;background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:8px"
							><?php echo esc_textarea( $interceptor_script ); ?></textarea>
						<button id="wms-copy-interceptor" class="button"
							style="position:absolute;top:6px;right:6px;font-size:11px">
							<?php esc_html_e( 'Copy', 'milner-stats' ); ?>
						</button>
					</div>
					<p style="margin:8px 0 0;font-size:12px;color:#888">
						<?php esc_html_e( 'After running: navigate to wordpress.com/stats/post/1/jeffmilner.com, wait for it to load, then run: _wmsCaptures()', 'milner-stats' ); ?>
					</p>
				</div>
			</details>

			<hr style="margin:32px 0">

			<?php // ── Section 2: Site-wide historical totals from file upload ── ?>
			<h2><?php esc_html_e( 'Site-Wide Historical Overview', 'milner-stats' ); ?></h2>
			<p style="font-size:13px;color:#555">
				<?php esc_html_e( 'Upload the Jetpack stats JSON export to see a year-by-year traffic overview. This is site-wide only (no per-post breakdown) and is shown here — it does not appear in per-post stats.', 'milner-stats' ); ?>
			</p>

			<?php if ( $has_history ) : ?>
				<?php self::render_history_table( $history ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:4px 0 20px">
					<?php wp_nonce_field( 'wms_jp_clear_history', '_wpnonce' ); ?>
					<input type="hidden" name="action" value="wms_jp_clear_history">
					<button type="submit" class="button"
						onclick="return confirm('<?php esc_attr_e( 'Delete all imported historical data? This cannot be undone.', 'milner-stats' ); ?>')">
						<?php esc_html_e( 'Clear Historical Data', 'milner-stats' ); ?>
					</button>
				</form>
				<strong style="font-size:13px"><?php esc_html_e( 'Replace with a new file:', 'milner-stats' ); ?></strong>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				enctype="multipart/form-data" style="margin-top:10px">
				<?php wp_nonce_field( 'wms_jp_import_file', '_wpnonce' ); ?>
				<input type="hidden" name="action" value="wms_jp_import_file">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="wms_json_file">
								<?php esc_html_e( 'Jetpack stats JSON file', 'milner-stats' ); ?>
							</label>
						</th>
						<td>
							<input type="file" id="wms_json_file" name="wms_json_file"
								accept=".json,application/json" required>
							<p class="description">
								<?php esc_html_e( 'The .json file downloaded from Jetpack Stats.', 'milner-stats' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php
				submit_button(
					$has_history
						? __( 'Replace Historical Data', 'milner-stats' )
						: __( 'Import Historical Data', 'milner-stats' )
				);
				?>
			</form>

			</div>
		</div>

		<script>
		( function () {
			var nonce   = <?php echo wp_json_encode( $nonce ); ?>;
			var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;

			// ── Copy button helper ────────────────────────────────────────────
			function makeCopyBtn( btnId, areaId ) {
				var btn  = document.getElementById( btnId );
				var area = document.getElementById( areaId );
				if ( ! btn || ! area ) return;
				btn.addEventListener( 'click', function () {
					area.select();
					document.execCommand( 'copy' );
					var orig = btn.textContent;
					btn.textContent = '<?php echo esc_js( __( 'Copied!', 'milner-stats' ) ); ?>';
					setTimeout( function () { btn.textContent = orig; }, 2000 );
				} );
			}
			makeCopyBtn( 'wms-copy-script',      'wms-script-out' );
			makeCopyBtn( 'wms-copy-export',      'wms-export-script' );
			makeCopyBtn( 'wms-copy-tm',          'wms-tm-script' );
			makeCopyBtn( 'wms-copy-interceptor', 'wms-interceptor-out' );

			// ── Import pasted data ─────────────────────────────────────────────
			var importBtn    = document.getElementById( 'wms-jp-import-data' );
			var pasteArea    = document.getElementById( 'wms-paste-data' );
			var importStatus = document.getElementById( 'wms-import-status' );
			var importLog    = document.getElementById( 'wms-import-log' );

			function logLine( msg ) {
				importLog.style.display = 'block';
				importLog.textContent  += msg + '\n';
				importLog.scrollTop     = importLog.scrollHeight;
			}

			importBtn.addEventListener( 'click', function () {
				var raw = pasteArea.value.trim();
				if ( ! raw ) {
					importStatus.textContent = '<?php echo esc_js( __( 'Nothing pasted yet.', 'milner-stats' ) ); ?>';
					return;
				}

				var parsed;
				try {
					parsed = JSON.parse( raw );
				} catch ( e ) {
					importStatus.textContent = '<?php echo esc_js( __( 'Invalid JSON — make sure you copied the full output after WMS_EXPORT:', 'milner-stats' ) ); ?>';
					return;
				}

				var posts = parsed.posts || {};
				var postIds = Object.keys( posts );
				if ( ! postIds.length ) {
					importStatus.textContent = '<?php echo esc_js( __( 'No post data found in the pasted JSON.', 'milner-stats' ) ); ?>';
					return;
				}

				importBtn.disabled    = true;
				importLog.textContent = '';
				importStatus.textContent = '<?php echo esc_js( __( 'Importing…', 'milner-stats' ) ); ?>';
				logLine( 'Sending ' + postIds.length + ' posts to server…' );

				var data = new URLSearchParams( {
					action:      'wms_jp_import_script_data',
					_ajax_nonce: nonce,
					payload:     raw,
				} );

				fetch( ajaxUrl, {
					method:      'POST',
					credentials: 'same-origin',
					body:        data,
				} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					importBtn.disabled = false;
					if ( res.success ) {
						var d = res.data;
						importStatus.textContent = '<?php echo esc_js( __( 'Done!', 'milner-stats' ) ); ?>';
						logLine( '\u2714 Imported ' + ( d.views || 0 ).toLocaleString() + ' views across '
							+ ( d.dates || 0 ).toLocaleString() + ' days for '
							+ ( d.posts_imported || 0 ) + ' posts.' );
						if ( d.posts_skipped ) {
							logLine( '\u21B7 ' + d.posts_skipped + ' posts skipped (already imported).' );
						}
						if ( d.log && d.log.length ) {
							d.log.forEach( function ( l ) { logLine( l ); } );
						}
					} else {
						importStatus.textContent = '<?php echo esc_js( __( 'Error', 'milner-stats' ) ); ?>';
						logLine( '\u2718 ' + ( res.data || 'unknown error' ) );
					}
				} )
				.catch( function ( e ) {
					importBtn.disabled       = false;
					importStatus.textContent = 'Network error';
					logLine( '\u2718 ' + e.message );
				} );
			} );

			// ── Clear per-post imported rows ───────────────────────────────────
			var clearLink = document.getElementById( 'wms-jp-clear-link' );
			if ( clearLink ) {
				clearLink.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					if ( ! confirm( '<?php echo esc_js( __( 'Delete all imported per-post rows? This cannot be undone.', 'milner-stats' ) ); ?>' ) ) return;
					var el = this;
					el.textContent = '<?php echo esc_js( __( 'Clearing…', 'milner-stats' ) ); ?>';
					fetch( ajaxUrl, {
						method:      'POST',
						credentials: 'same-origin',
						body:        new URLSearchParams( { action: 'wms_jp_clear_import', _ajax_nonce: nonce } ),
					} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( res.success ) {
							el.closest( 'div' ).innerHTML =
								'<strong style="color:#00a32a">&#10003; Cleared '
								+ ( res.data.deleted || 0 ).toLocaleString() + ' rows.</strong>';
						}
					} );
				} );
			}
		} )();
		</script>
		<?php
	}

	/**
	 * Render the year-by-year historical traffic table.
	 *
	 * @param array<string,int> $history  ['YYYY-MM-DD' => views]
	 */
	private static function render_history_table( array $history ): void {
		$dates = array_keys( $history );
		sort( $dates );
		$date_from   = reset( $dates );
		$date_to     = end( $dates );
		$grand_total = array_sum( $history );

		$by_year = [];
		foreach ( $history as $date => $views ) {
			$year             = substr( $date, 0, 4 );
			$by_year[ $year ] = ( $by_year[ $year ] ?? 0 ) + $views;
		}
		ksort( $by_year );
		?>
		<div style="background:#d4edda;border:1px solid #c3e6cb;border-radius:6px;padding:12px 16px;margin-bottom:16px;font-size:13px">
			&#10003;&nbsp;<?php
			printf(
				/* translators: 1: total views, 2: start date, 3: end date */
				esc_html__( '%1$s total site-wide views, %2$s through %3$s.', 'milner-stats' ),
				'<strong>' . esc_html( number_format_i18n( $grand_total ) ) . '</strong>',
				esc_html( $date_from ),
				esc_html( $date_to )
			);
			?>
		</div>
		<h3 style="font-size:13px;font-weight:600;margin:0 0 8px">
			<?php esc_html_e( 'Historical Views by Year', 'milner-stats' ); ?>
		</h3>
		<table class="widefat striped" style="max-width:380px;margin-bottom:8px">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Year', 'milner-stats' ); ?></th>
					<th style="text-align:right"><?php esc_html_e( 'Views', 'milner-stats' ); ?></th>
					<th style="text-align:right"><?php esc_html_e( '% of Total', 'milner-stats' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $by_year as $year => $views ) : ?>
				<tr>
					<td><?php echo esc_html( $year ); ?></td>
					<td style="text-align:right"><?php echo esc_html( number_format_i18n( $views ) ); ?></td>
					<td style="text-align:right">
						<?php echo esc_html( number_format( $views / $grand_total * 100, 1 ) ); ?>%
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<th><?php esc_html_e( 'Total', 'milner-stats' ); ?></th>
					<th style="text-align:right"><?php echo esc_html( number_format_i18n( $grand_total ) ); ?></th>
					<th style="text-align:right">100%</th>
				</tr>
			</tfoot>
		</table>
		<?php
	}

	// ── Form handler: file upload (site-wide totals) ──────────────────────────

	public static function handle_file_upload(): void {
		check_admin_referer( 'wms_jp_import_file' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'milner-stats' ) );
		}

		$redirect = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int is appropriate sanitization for an upload error code.
		$upload_err = (int) ( $_FILES['wms_json_file']['error'] ?? UPLOAD_ERR_NO_FILE );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array consumed field-by-field; name is sanitized via sanitize_file_name(), tmp_name via wp_handle_upload().
		if ( empty( $_FILES['wms_json_file'] ) || UPLOAD_ERR_OK !== $upload_err ) {
			wp_safe_redirect( add_query_arg( [
				'wms_import' => 'error',
				'wms_msg'    => rawurlencode( 'Upload error code: ' . $upload_err ),
			], $redirect ) );
			exit;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array consumed field-by-field; name is sanitized via sanitize_file_name(), tmp_name via wp_handle_upload().
		$file = $_FILES['wms_json_file'];
		$ext  = strtolower( pathinfo( sanitize_file_name( $file['name'] ), PATHINFO_EXTENSION ) );
		if ( 'json' !== $ext ) {
			wp_safe_redirect( add_query_arg( [
				'wms_import' => 'error',
				'wms_msg'    => rawurlencode( 'Only .json files are accepted.' ),
			], $redirect ) );
			exit;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local tmp file
		$contents = file_get_contents( $file['tmp_name'] );
		if ( false === $contents ) {
			wp_safe_redirect( add_query_arg( [
				'wms_import' => 'error',
				'wms_msg'    => rawurlencode( 'Could not read the uploaded file.' ),
			], $redirect ) );
			exit;
		}

		$decoded = json_decode( $contents, true );
		if ( null === $decoded || JSON_ERROR_NONE !== json_last_error() ) {
			wp_safe_redirect( add_query_arg( [
				'wms_import' => 'error',
				'wms_msg'    => rawurlencode( 'File is not valid JSON.' ),
			], $redirect ) );
			exit;
		}

		$data = self::parse_jetpack_export( $decoded );
		if ( is_wp_error( $data ) ) {
			wp_safe_redirect( add_query_arg( [
				'wms_import' => 'error',
				'wms_msg'    => rawurlencode( $data->get_error_message() ),
			], $redirect ) );
			exit;
		}

		update_option( self::OPTION_KEY, $data, false );

		wp_safe_redirect( add_query_arg( 'wms_import', 'imported', $redirect ) );
		exit;
	}

	/**
	 * Parse a Jetpack stats JSON export into a ['YYYY-MM-DD' => views] array.
	 *
	 * @param  array             $decoded
	 * @return array<string,int>|WP_Error
	 */
	private static function parse_jetpack_export( array $decoded ) {
		$body = isset( $decoded['body'] ) && is_array( $decoded['body'] )
			? $decoded['body']
			: $decoded;

		if ( empty( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return new WP_Error(
				'invalid_format',
				'JSON does not contain a "data" array. Make sure you uploaded the correct Jetpack stats export file.'
			);
		}

		$fields     = $body['fields'] ?? [];
		$period_idx = array_search( 'period', $fields, true );
		$views_idx  = array_search( 'views',  $fields, true );
		if ( false === $period_idx ) $period_idx = 0;
		if ( false === $views_idx  ) $views_idx  = 1;

		$result = [];
		foreach ( $body['data'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$date  = $row[ $period_idx ] ?? null;
			$views = $row[ $views_idx  ] ?? 0;
			if ( ! $date || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				continue;
			}
			$count = (int) $views;
			if ( $count > 0 ) {
				$result[ sanitize_text_field( $date ) ] = $count;
			}
		}

		if ( empty( $result ) ) {
			return new WP_Error( 'no_data', 'No valid date/view rows found in the file.' );
		}

		return $result;
	}

	// ── Form handler: clear history ───────────────────────────────────────────

	public static function handle_clear_history(): void {
		check_admin_referer( 'wms_jp_clear_history' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'milner-stats' ) );
		}

		delete_option( self::OPTION_KEY );

		wp_safe_redirect( add_query_arg(
			'wms_import', 'cleared',
			admin_url( 'admin.php?page=' . self::MENU_SLUG )
		) );
		exit;
	}

	// ── AJAX: process pasted browser-script output ────────────────────────────

	public static function ajax_import_script_data(): void {
		check_ajax_referer( 'wms_jp_import' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded below
		$raw = $_POST['payload'] ?? '';
		if ( ! $raw ) {
			wp_send_json_error( 'No payload received.' );
		}

		$decoded = json_decode( wp_unslash( $raw ), true );
		if ( null === $decoded || JSON_ERROR_NONE !== json_last_error() ) {
			wp_send_json_error( 'Payload is not valid JSON.' );
		}

		$posts_data = $decoded['posts'] ?? null;
		if ( ! is_array( $posts_data ) || empty( $posts_data ) ) {
			wp_send_json_error( 'No posts key found in payload.' );
		}

		$total_views    = 0;
		$total_dates    = 0;
		$posts_imported = 0;
		$posts_skipped  = 0;
		$log            = [];

		foreach ( $posts_data as $post_id_raw => $data_rows ) {
			$post_id = absint( $post_id_raw );
			if ( ! $post_id || ! is_array( $data_rows ) ) {
				continue;
			}

			if ( self::has_imported_data( $post_id ) ) {
				$posts_skipped++;
				continue;
			}

			// Convert [[date, views], ...] to ['date' => views]
			$daily = [];
			foreach ( $data_rows as $row ) {
				if ( ! is_array( $row ) || ! isset( $row[0], $row[1] ) ) {
					continue;
				}
				$date  = sanitize_text_field( $row[0] );
				$count = (int) $row[1];
				if ( $count > 0 && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
					$daily[ $date ] = $count;
				}
			}

			if ( empty( $daily ) ) {
				continue;
			}

			$counts          = self::insert_rows( $post_id, $daily );
			$total_views    += $counts['views'];
			$total_dates    += $counts['dates'];
			$posts_imported++;

			$title = get_the_title( $post_id );
			$log[] = sprintf(
				'✔ [%d] %s — %s views across %d days',
				$post_id,
				$title,
				number_format( $counts['views'] ),
				$counts['dates']
			);
		}

		wp_send_json_success( [
			'views'          => $total_views,
			'dates'          => $total_dates,
			'posts_imported' => $posts_imported,
			'posts_skipped'  => $posts_skipped,
			'log'            => $log,
		] );
	}

	// ── AJAX: clear per-post synthetic rows ───────────────────────────────────

	public static function ajax_clear_import(): void {
		check_ajax_referer( 'wms_jp_import' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}

		global $wpdb;
		$table = $wpdb->prefix . WMS_TABLE_NAME;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- intentional DELETE of import rows; $table is $wpdb->prefix + plugin constant.
		$deleted = (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM `{$table}` WHERE ip_hash = %s", self::IMPORT_MARK )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_send_json_success( [ 'deleted' => $deleted ] );
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Return true if this post already has imported rows.
	 */
	private static function has_imported_data( int $post_id ): bool {
		global $wpdb;
		$table = $wpdb->prefix . WMS_TABLE_NAME;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- existence check; $table is $wpdb->prefix + plugin constant.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM `{$table}` WHERE post_id = %d AND ip_hash = %s LIMIT 1",
				$post_id,
				self::IMPORT_MARK
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Bulk-insert synthetic view rows for a post's historical data.
	 *
	 * @param  int               $post_id
	 * @param  array<string,int> $daily    ['YYYY-MM-DD' => view_count]
	 * @return array{views:int, dates:int}
	 */
	private static function insert_rows( int $post_id, array $daily ): array {
		global $wpdb;
		$table       = $wpdb->prefix . WMS_TABLE_NAME;
		$total_views = 0;
		$total_dates = 0;
		$buffer      = [];
		$chunk_size  = 500;

		foreach ( $daily as $date => $count ) {
			$viewed_at = $date . ' 12:00:00';
			for ( $i = 0; $i < $count; $i++ ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$buffer[] = $wpdb->prepare( '(%d, %s, %s, 0)', $post_id, $viewed_at, self::IMPORT_MARK );
			}
			$total_dates++;
			$total_views += $count;

			if ( count( $buffer ) >= $chunk_size ) {
				self::flush_buffer( $table, $buffer );
				$buffer = [];
			}
		}

		if ( ! empty( $buffer ) ) {
			self::flush_buffer( $table, $buffer );
		}

		return [ 'views' => $total_views, 'dates' => $total_dates ];
	}

	/**
	 * Execute one bulk INSERT for a buffer of prepared value strings.
	 */
	private static function flush_buffer( string $table, array $buffer ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- bulk INSERT of pre-prepared value tuples; $table is $wpdb->prefix + plugin constant.
		$wpdb->query(
			"INSERT INTO `{$table}` (post_id, viewed_at, ip_hash, is_new_visitor) VALUES "
			. implode( ', ', $buffer )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}
}
