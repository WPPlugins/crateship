<?php
/**
 * Dashboard Page Template
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var \Crateship\Controllers\Admin\DashboardController $controller */
$controller = $view_args['controller'] ?? null;

$plugin_status = $controller ? $controller->get_plugin_status() : array();
$last_migration = $controller ? $controller->get_last_migration() : array();
?>

<div class="wrap crateship-dashboard">
	<h1><?php esc_html_e( 'Dashboard', 'crateship' ); ?></h1>

	<div class="crateship-status-cards">
		<div class="status-card">
			<h3><?php esc_html_e( 'Plugin Status', 'crateship' ); ?></h3>
			<div class="status-indicator status-<?php echo esc_attr( $plugin_status['status'] ?? 'active' ); ?>">
				<span class="status-label"><?php echo esc_html( $plugin_status['label'] ?? __( 'Active', 'crateship' ) ); ?></span>
			</div>
			<p class="status-description"><?php echo esc_html( $plugin_status['description'] ?? __( 'Plugin is running normally', 'crateship' ) ); ?></p>
		</div>

		<div class="status-card">
			<h3><?php esc_html_e( 'Last Migration', 'crateship' ); ?></h3>
			<div id="crateship-last-migration-content">
				<div class="migration-status status-<?php echo esc_attr( $last_migration['status'] ?? 'none' ); ?>">
					<span class="status-label"><?php echo esc_html( $last_migration['label'] ?? __( 'No migrations yet', 'crateship' ) ); ?></span>
				</div>
				<?php if ( ! empty( $last_migration['date'] ) ) : ?>
					<p class="migration-date"><?php echo esc_html( $last_migration['date'] ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<div class="status-card">
			<h3><?php esc_html_e( 'System Requirements', 'crateship' ); ?></h3>
			<ul class="requirements-list">
				<li class="requirement <?php echo esc_attr( $plugin_status['php_version']['passed'] ?? true ? 'passed' : 'failed' ); ?>">
					<span class="requirement-label"><?php esc_html_e( 'PHP Version', 'crateship' ); ?></span>
					<span class="requirement-value"><?php echo esc_html( $plugin_status['php_version']['current'] ?? PHP_VERSION ); ?></span>
				</li>
				<li class="requirement <?php echo esc_attr( $plugin_status['wp_version']['passed'] ?? true ? 'passed' : 'failed' ); ?>">
					<span class="requirement-label"><?php esc_html_e( 'WordPress Version', 'crateship' ); ?></span>
					<span class="requirement-value"><?php echo esc_html( $plugin_status['wp_version']['current'] ?? get_bloginfo( 'version' ) ); ?></span>
				</li>
			</ul>
		</div>
	</div>

	<div class="crateship-quick-actions">
		<h2><?php esc_html_e( 'Quick Actions', 'crateship' ); ?></h2>
		<div class="action-buttons">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=crateship-export' ) ); ?>" class="button button-primary button-large">
				<span class="dashicons dashicons-upload"></span>
				<?php esc_html_e( 'Export', 'crateship' ); ?>
			</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=crateship-import' ) ); ?>" class="button button-secondary button-large">
				<span class="dashicons dashicons-download"></span>
				<?php esc_html_e( 'Import', 'crateship' ); ?>
			</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=crateship-settings' ) ); ?>" class="button button-secondary button-large">
				<span class="dashicons dashicons-admin-generic"></span>
				<?php esc_html_e( 'Settings', 'crateship' ); ?>
			</a>
		</div>
	</div>

	<div class="crateship-recent-activity">
		<h2><?php esc_html_e( 'Recent Activity', 'crateship' ); ?></h2>
		<div id="crateship-recent-activity-content">
			<?php if ( ! empty( $last_migration ) && isset( $last_migration['activity'] ) ) : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Date', 'crateship' ); ?></th>
							<th><?php esc_html_e( 'Type', 'crateship' ); ?></th>
							<th><?php esc_html_e( 'Status', 'crateship' ); ?></th>
							<th><?php esc_html_e( 'Details', 'crateship' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $last_migration['activity'] as $activity ) : ?>
							<tr>
								<td><?php echo esc_html( $activity['date'] ); ?></td>
								<td><?php echo esc_html( $activity['type'] ); ?></td>
								<td>
									<span class="status-badge status-<?php echo esc_attr( $activity['status'] ); ?>">
										<?php echo esc_html( $activity['status_label'] ); ?>
									</span>
								</td>
								<td><?php echo esc_html( $activity['details'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p><?php esc_html_e( 'No recent activity.', 'crateship' ); ?></p>
			<?php endif; ?>
		</div>
	</div>
</div>

<?php ob_start(); ?>
(function( $ ) {
	'use strict';

	// Fetch the current plugin status and recent activity via a dedicated,
	// explicitly non-cacheable AJAX request, and replace the initial
	// server-rendered content with it. This is a deliberate belt-and-braces
	// measure: some hosting environments' caching layers can, in specific
	// circumstances, serve a stale copy of this admin page's initial HTML.
	// A fresh AJAX call — fired only after the page has already loaded, to
	// a URL the browser has no prior cached response for — is not affected
	// by that, so the data shown always reflects what's actually in the
	// database right now, regardless of any full-page caching upstream.
	function crateshipRefreshDashboard() {
		$.ajax({
			url: ajaxurl,
			type: 'POST',
			cache: false,
			data: {
				action: 'crateship_get_dashboard_data',
				nonce: '<?php echo esc_js( wp_create_nonce( 'crateship_dashboard' ) ); ?>',
				_: Date.now()
			},
			success: function( response ) {
				if ( ! response || ! response.success || ! response.data ) {
					return;
				}

				var lastMigration = response.data.last_migration || {};
				var $migrationContent = $( '#crateship-last-migration-content' );
				var $activityContent = $( '#crateship-recent-activity-content' );

				var statusClass = lastMigration.status || 'none';
				var label = lastMigration.label || '<?php echo esc_js( __( 'No migrations yet', 'crateship' ) ); ?>';

				var migrationHtml = '<div class="migration-status status-' + statusClass + '">'
					+ '<span class="status-label"></span></div>';
				if ( lastMigration.date ) {
					migrationHtml += '<p class="migration-date"></p>';
				}
				$migrationContent.html( migrationHtml );
				$migrationContent.find( '.status-label' ).text( label );
				if ( lastMigration.date ) {
					$migrationContent.find( '.migration-date' ).text( lastMigration.date );
				}

				var activity = lastMigration.activity || [];
				if ( activity.length === 0 ) {
					$activityContent.html( '<p><?php echo esc_js( __( 'No recent activity.', 'crateship' ) ); ?></p>' );
					return;
				}

				var $table = $(
					'<table class="wp-list-table widefat fixed striped"><thead><tr>'
					+ '<th><?php echo esc_js( __( 'Date', 'crateship' ) ); ?></th>'
					+ '<th><?php echo esc_js( __( 'Type', 'crateship' ) ); ?></th>'
					+ '<th><?php echo esc_js( __( 'Status', 'crateship' ) ); ?></th>'
					+ '<th><?php echo esc_js( __( 'Details', 'crateship' ) ); ?></th>'
					+ '</tr></thead><tbody></tbody></table>'
				);
				var $tbody = $table.find( 'tbody' );

				activity.forEach( function( entry ) {
					var $row = $( '<tr><td></td><td></td><td><span class="status-badge"></span></td><td></td></tr>' );
					var $cells = $row.find( 'td' );
					$cells.eq( 0 ).text( entry.date || '' );
					$cells.eq( 1 ).text( entry.type || '' );
					$row.find( '.status-badge' )
						.addClass( 'status-' + ( entry.status || '' ) )
						.text( entry.status_label || '' );
					$cells.eq( 3 ).text( entry.details || '' );
					$tbody.append( $row );
				} );

				$activityContent.empty().append( $table );
			}
		} );
	}

	$( function() {
		crateshipRefreshDashboard();
	} );

	// Also refresh when the page is restored from the browser's
	// back/forward cache (bfcache) — a common instant-navigation
	// optimization that restores the page from memory without firing a
	// new network request or re-running the document-ready handler
	// above. Without this, navigating back to the dashboard (or in some
	// browsers, even a plain link click that qualifies for bfcache) can
	// silently show whatever was last rendered, regardless of how
	// current the underlying data actually is.
	window.addEventListener( 'pageshow', function( event ) {
		if ( event.persisted ) {
			crateshipRefreshDashboard();
		}
	} );
})( jQuery );
<?php wp_add_inline_script( 'crateship-admin', ob_get_clean() ); ?>

