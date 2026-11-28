<?php
/**
 * Logs Page Template
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var \Crateship\Controllers\Admin\LogsController $controller */
$controller = $view_args['controller'] ?? null;

$errors = $controller ? $controller->get_errors() : array();
$notices = $controller ? $controller->get_notices() : array();
$logs = $controller ? $controller->get_logs() : array();
?>

<div class="wrap crateship-logs">
	<h1><?php esc_html_e( 'Migration Logs', 'crateship' ); ?></h1>

	<?php if ( ! empty( $notices ) ) : ?>
		<?php foreach ( $notices as $notice ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible">
				<p><?php echo esc_html( $notice['message'] ); ?></p>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>

	<?php if ( ! empty( $errors ) ) : ?>
		<div class="notice notice-error">
			<p><strong><?php esc_html_e( 'Errors:', 'crateship' ); ?></strong></p>
			<ul>
				<?php foreach ( $errors as $error ) : ?>
					<li><?php echo esc_html( $error ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<div class="card">
		<h2><?php esc_html_e( 'Migration Logs', 'crateship' ); ?></h2>
		<p><?php esc_html_e( 'View and manage migration operation logs.', 'crateship' ); ?></p>

		<form method="post" action="">
			<?php wp_nonce_field( 'crateship_logs_nonce', 'crateship_logs_nonce_field' ); ?>

			<input type="hidden" name="crateship_action" value="filter_logs">

			<div class="tablenav top">
				<div class="alignleft actions">
					<select name="log_level">
						<option value=""><?php esc_html_e( 'All Levels', 'crateship' ); ?></option>
						<option value="debug"><?php esc_html_e( 'Debug', 'crateship' ); ?></option>
						<option value="info"><?php esc_html_e( 'Info', 'crateship' ); ?></option>
						<option value="warning"><?php esc_html_e( 'Warning', 'crateship' ); ?></option>
						<option value="error"><?php esc_html_e( 'Error', 'crateship' ); ?></option>
					</select>
					<select name="log_type">
						<option value=""><?php esc_html_e( 'All Types', 'crateship' ); ?></option>
						<option value="export"><?php esc_html_e( 'Export', 'crateship' ); ?></option>
						<option value="import"><?php esc_html_e( 'Import', 'crateship' ); ?></option>
						<option value="restore"><?php esc_html_e( 'Restore', 'crateship' ); ?></option>
					</select>
					<input type="submit" class="button" value="<?php esc_attr_e( 'Filter', 'crateship' ); ?>">
				</div>
				<div class="alignright actions">
					<input type="submit" class="button" name="export_logs" value="<?php esc_attr_e( 'Export Logs', 'crateship' ); ?>">
					<input type="submit" class="button" name="clear_logs" value="<?php esc_attr_e( 'Clear Logs', 'crateship' ); ?>">
				</div>
				<br class="clear">
			</div>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col" class="manage-column column-date"><?php esc_html_e( 'Date', 'crateship' ); ?></th>
						<th scope="col" class="manage-column column-type"><?php esc_html_e( 'Type', 'crateship' ); ?></th>
						<th scope="col" class="manage-column column-level"><?php esc_html_e( 'Level', 'crateship' ); ?></th>
						<th scope="col" class="manage-column column-message"><?php esc_html_e( 'Message', 'crateship' ); ?></th>
						<th scope="col" class="manage-column column-session"><?php esc_html_e( 'Session', 'crateship' ); ?></th>
						<th scope="col" class="manage-column column-actions"><?php esc_html_e( 'Actions', 'crateship' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! empty( $logs ) ) : ?>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td><?php echo esc_html( $log['date'] ); ?></td>
								<td>
									<span class="log-type-badge log-type-<?php echo esc_attr( $log['type'] ); ?>">
										<?php echo esc_html( $log['type'] ); ?>
									</span>
								</td>
								<td>
									<span class="log-level-badge log-level-<?php echo esc_attr( $log['level'] ); ?>">
										<?php echo esc_html( $log['level'] ); ?>
									</span>
								</td>
								<td><?php echo esc_html( $log['message'] ); ?></td>
								<td><code><?php echo esc_html( $log['session_id'] ); ?></code></td>
								<td>
									<button type="button" class="button button-small view-log-details" data-log-id="<?php echo esc_attr( $log['id'] ); ?>">
										<?php esc_html_e( 'View', 'crateship' ); ?>
									</button>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php else : ?>
						<tr>
							<td colspan="6">
								<p><?php esc_html_e( 'No migration logs found.', 'crateship' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
				</tbody>
			</table>
		</form>
	</div>

	<div id="log-details-modal" class="crateship-modal" style="display: none;">
		<div class="modal-content">
			<div class="modal-header">
				<h3><?php esc_html_e( 'Log Details', 'crateship' ); ?></h3>
				<button type="button" class="button button-small close-modal"><?php esc_html_e( 'Close', 'crateship' ); ?></button>
			</div>
			<div class="modal-body">
				<pre id="log-details-content"></pre>
			</div>
		</div>
	</div>
</div>


<?php ob_start(); ?>
jQuery(document).ready(function($) {
	$('.view-log-details').on('click', function() {
		var logId = $(this).data('log-id');
		// AJAX call to fetch log details
		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'crateship_get_log_details',
				log_id: logId,
				nonce: '<?php echo esc_js( wp_create_nonce( 'crateship_log_details_nonce' ) ); ?>'
			},
			success: function(response) {
				if (response.success) {
					$('#log-details-content').text(JSON.stringify(response.data, null, 2));
					$('#log-details-modal').show();
				}
			}
		});
	});

	$('.close-modal').on('click', function() {
		$('#log-details-modal').hide();
	});

	$('#log-details-modal').on('click', function(e) {
		if (e.target === this) {
			$(this).hide();
		}
	});
});
<?php wp_add_inline_script( 'crateship-admin', ob_get_clean() ); ?>
