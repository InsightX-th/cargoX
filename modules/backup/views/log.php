<?php
/**
 * Copyright (C) 2026 InsightX. GPLv3 or later. Original work by InsightX.
 * Error log screen — one entry per failed export/import/backup step, so an
 * admin can see what went wrong without needing server/PHP error log access.
 * With verbose logging on it also carries the full diagnostic trace (step
 * timings, S3 request details, loopback delivery, browser-side failures).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$isx_verbose = ISX_Logger::is_verbose();
$isx_filter  = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : '';
$isx_log     = ISX_Logger::entries_since();
$isx_columns = ISX_Logger::render_columns( $isx_log['entries'], $isx_filter );
$isx_titles  = array(
	'browser' => __( 'Browser log', 'insightx-backup' ),
	'server'  => __( 'Server log', 'insightx-backup' ),
);
?>
<div class="wrap isx-wrap">
	<?php ISX_Admin::tabs(); ?>
	<div class="isx-card">
		<h1 class="isx-title"><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Error Log', 'insightx-backup' ); ?></h1>
		<p class="isx-muted"><?php esc_html_e( 'Match browser and PHP download events using the same download_id.', 'insightx-backup' ); ?></p>

		<?php if ( isset( $_GET['cleared'] ) ) : ?>
			<div class="isx-progress-warning" style="background:#e3f9f0;border-color:#a7ecd2;color:#0f766e;">
				<?php esc_html_e( 'Log cleared', 'insightx-backup' ); ?>
			</div>
		<?php endif; ?>

		<?php if ( isset( $_GET['verbose_saved'] ) ) : ?>
			<div class="isx-progress-warning" style="background:#e3f9f0;border-color:#a7ecd2;color:#0f766e;">
				<?php esc_html_e( 'Log settings saved', 'insightx-backup' ); ?>
			</div>
		<?php endif; ?>

		<form method="post" style="margin:16px 0;padding:14px 16px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;">
			<?php wp_nonce_field( 'isx_log_verbose' ); ?>
			<label style="display:flex;gap:8px;align-items:flex-start;cursor:pointer;">
				<input type="checkbox" name="isx_verbose" value="1" <?php checked( $isx_verbose ); ?> style="margin-top:3px;">
				<span>
					<strong><?php esc_html_e( 'Enable verbose logging', 'insightx-backup' ); ?></strong><br>
					<span class="isx-muted" style="font-size:12px;">
						<?php esc_html_e( 'Records every step with timings, Storage connection details (cURL errno / timing / response headers) and browser-side errors — only enable while troubleshooting, the log gets very long', 'insightx-backup' ); ?>
					</span>
				</span>
			</label>
			<button type="submit" name="isx_log_verbose_save" value="1" class="button isx-btn isx-btn-secondary" style="margin-top:10px;">
				<?php esc_html_e( 'Save', 'insightx-backup' ); ?>
			</button>
		</form>

		<p style="margin-bottom:8px;">
			<?php esc_html_e( 'Filter by level:', 'insightx-backup' ); ?>
			<?php
			$isx_levels = array(
				''      => __( 'All', 'insightx-backup' ),
				'error' => __( 'Error', 'insightx-backup' ),
				'warn'  => __( 'Warning', 'insightx-backup' ),
				'info'  => __( 'Info', 'insightx-backup' ),
				'debug' => __( 'Debug', 'insightx-backup' ),
			);
			foreach ( $isx_levels as $isx_key => $isx_label ) :
				$isx_url = add_query_arg(
					array(
						'page'  => 'isx_log',
						'level' => $isx_key,
					),
					admin_url( 'admin.php' )
				);
				?>
				<a href="<?php echo esc_url( $isx_url ); ?>" style="margin-right:10px;<?php echo $isx_filter === $isx_key ? 'font-weight:600;text-decoration:none;' : ''; ?>"><?php echo esc_html( $isx_label ); ?></a>
			<?php endforeach; ?>
		</p>

		<div id="isx-log-columns" data-cursor="<?php echo esc_attr( $isx_log['cursor'] ); ?>" data-level="<?php echo esc_attr( $isx_filter ); ?>">
			<?php foreach ( $isx_titles as $isx_side => $isx_title ) : ?>
				<section class="isx-terminal" aria-labelledby="isx-log-title-<?php echo esc_attr( $isx_side ); ?>">
					<h2 class="isx-terminal-head" id="isx-log-title-<?php echo esc_attr( $isx_side ); ?>"><?php echo esc_html( $isx_title ); ?></h2>
					<pre class="isx-terminal-body" data-side="<?php echo esc_attr( $isx_side ); ?>" tabindex="0" aria-labelledby="isx-log-title-<?php echo esc_attr( $isx_side ); ?>"><?php echo $isx_columns[ $isx_side ]; // phpcs:ignore WordPress.Security.EscapeOutput -- already escaped ?></pre>
					<p class="isx-terminal-empty" <?php echo $isx_columns[ $isx_side ] !== '' ? 'hidden' : ''; ?>><?php esc_html_e( 'No log entries yet', 'insightx-backup' ); ?></p>
				</section>
			<?php endforeach; ?>
		</div>
		<p class="isx-muted"><?php esc_html_e( 'Browser log shows events reported by the CargoX page. Server log shows events recorded by CargoX in PHP. Web server and CDN logs remain with your hosting provider.', 'insightx-backup' ); ?></p>
		<script>
		(function ($) {
			var $columns = $('#isx-log-columns');
			var $panes = $columns.find('[data-side]');
			var cursor = $columns.attr('data-cursor');
			var level = $columns.attr('data-level');

			$panes.each(function () { this.scrollTop = this.scrollHeight; });

			function poll() {
				$.post(isx.ajax_url, { action: 'isx_log_poll', nonce: isx.nonce, since: cursor, level: level })
					.done(function (res) {
						if (!res || !res.success || !res.data.columns) { return; }
						cursor = res.data.cursor;
						$panes.each(function () {
							var $pane = $(this);
							var html = res.data.columns[$pane.attr('data-side')];
							var atBottom = this.scrollHeight - this.scrollTop - this.clientHeight < 40;
							if (res.data.reset) {
								$pane.empty();
							}
							if (html) {
								$pane.append(html);
							}
							$pane.next('.isx-terminal-empty').prop('hidden', this.hasChildNodes());
							if (atBottom || res.data.reset) {
								this.scrollTop = this.scrollHeight;
							}
						});
					})
					.always(function () {
						window.setTimeout(poll, 2000);
					});
			}
			window.setTimeout(poll, 2000);
		})(jQuery);
		</script>

		<div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap;">
			<form method="post">
				<?php wp_nonce_field( 'isx_log_download' ); ?>
				<button type="submit" name="isx_log_download" value="1" class="button isx-btn isx-btn-secondary">
					<span class="dashicons dashicons-download"></span>
					<?php esc_html_e( 'Download Log', 'insightx-backup' ); ?>
				</button>
			</form>
			<form method="post" onsubmit="return window.confirm('<?php echo esc_js( __( 'Clear the entire log?', 'insightx-backup' ) ); ?>');">
				<?php wp_nonce_field( 'isx_log_clear' ); ?>
				<button type="submit" name="isx_log_clear" value="1" class="button isx-btn isx-btn-secondary"><?php esc_html_e( 'Clear Log', 'insightx-backup' ); ?></button>
			</form>
		</div>
	</div>
	<?php // The system-info block that used to sit here is still written into the ?>
	<?php // downloaded log file (see ISX_Admin::ajax_log_download()), which is the ?>
	<?php // only place it was ever needed — on screen it was a wall of text nobody ?>
	<?php // reads, between the log and the bottom of the page. ?>
</div>
