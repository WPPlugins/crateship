<?php
/**
 * Export Page Template
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var \Crateship\Controllers\Admin\ExportController $controller */
$controller = $view_args['controller'] ?? null;

$errors = $controller ? $controller->get_errors() : array();
$notices = $controller ? $controller->get_notices() : array();
?>

<div class="wrap crateship-export">
	<h1><?php esc_html_e( 'Export', 'crateship' ); ?></h1>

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
		<h2><?php esc_html_e( 'Create Migration Package', 'crateship' ); ?></h2>
		<p><?php esc_html_e( 'Configure your export settings and create a migration package.', 'crateship' ); ?></p>

		<form id="export-form" method="post" action="" enctype="multipart/form-data">
			<?php wp_nonce_field( 'crateship_export_nonce', 'crateship_export_nonce_field' ); ?>

			<input type="hidden" name="crateship_action" value="start_export">

			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="package_name"><?php esc_html_e( 'Migration Package Name', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="text" 
							id="package_name" 
							name="package_name" 
							value="<?php echo esc_attr( 'migration-' . gmdate( 'Y-m-d-H-i-s' ) ); ?>" 
							class="regular-text"
							required>
						<p class="description"><?php esc_html_e( 'Name for the migration package (auto-generated if left blank).', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="include_database"><?php esc_html_e( 'Include Database', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="include_database" 
							name="include_database" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Export the WordPress database.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="include_files"><?php esc_html_e( 'Include Files', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="include_files" 
							name="include_files" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Export WordPress files (uploads, themes, plugins).', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="include_uploads"><?php esc_html_e( 'Include Uploads', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="include_uploads" 
							name="include_uploads" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Export the wp-content/uploads directory.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="include_themes"><?php esc_html_e( 'Include Themes', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="include_themes" 
							name="include_themes" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Export the wp-content/themes directory.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="include_plugins"><?php esc_html_e( 'Include Plugins', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="include_plugins" 
							name="include_plugins" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Export the wp-content/plugins directory.', 'crateship' ); ?></p>
					</td>
				</tr>
			</table>

			<button type="submit" class="button button-primary" id="submit-export"><?php esc_html_e( 'Start Export', 'crateship' ); ?></button>
		</form>
	</div>

	<div class="card" id="export-progress-container" style="display: none;">
		<h2><?php esc_html_e( 'Export Progress', 'crateship' ); ?></h2>
		<div class="progress-bar-container">
			<div class="progress-bar">
				<div class="progress-fill" id="export-progress-fill" style="width: 0%;"></div>
			</div>
			<div class="progress-text" id="export-progress-text">0%</div>
		</div>
		<div class="progress-status" id="export-progress-status">
			<p><?php esc_html_e( 'Preparing export...', 'crateship' ); ?></p>
		</div>
		<div class="progress-details" id="export-progress-details"></div>
	</div>
</div>


<?php ob_start(); ?>
jQuery(document).ready(function($) {
	console.log('[Crateship] Export polling version: 2026-07-29-v2');
	
	var exportSessionId = null;
	var exportPollingTimer = null;
	var exportPollingActive = false;

	$('#export-form').on('submit', function(e) {
		e.preventDefault();
		console.log('[Crateship] Export form submitted');
		console.log('[Crateship] AJAX URL:', crateship.ajaxUrl);

		// Get form data.
		var formData = new FormData(this);
		formData.append('nonce', $('#crateship_export_nonce_field').val());
		formData.append('action', 'crateship_start_export');
		console.log('[Crateship] About to send AJAX request with action: crateship_start_export');

		// Show progress container.
		$('#export-progress-container').show();
		$('#submit-export').prop('disabled', true);

		// Start export via AJAX.
		$.ajax({
			url: crateship.ajaxUrl,
			type: 'POST',
			data: formData,
			processData: false,
			contentType: false,
			success: function(response) {
				if (response.success) {
					exportSessionId = response.data.session_id;
					
					if (response.data.finished) {
						// Export completed immediately (small site).
						updateProgress(100, 'completed');
						showDownloadButton(response.data.download_url);
					} else {
						// Export in progress, start polling.
						updateProgress(response.data.percentage, 'in_progress');
						console.log('[Crateship] Starting polling for session:', exportSessionId);
						pollExportProgress(exportSessionId);
					}
				} else {
					showError(response.data.message);
					$('#submit-export').prop('disabled', false);
				}
			},
			error: function(xhr, status, error) {
				showError('Export failed: ' + error);
				$('#submit-export').prop('disabled', false);
			}
		});
	});

	function pollExportProgress(sessionId) {
		// Prevent duplicate polling requests
		if (exportPollingActive) {
			console.log('[Crateship] Poll already running, skipping duplicate request');
			return;
		}

		// Clear any existing timer to prevent duplicate polling
		if (exportPollingTimer) {
			clearTimeout(exportPollingTimer);
			exportPollingTimer = null;
		}

		// Mark polling as active
		exportPollingActive = true;
		console.log('[Crateship] Polling export:', sessionId);
		console.log('[Crateship] Sending progress request:', sessionId);

		$.ajax({
			url: crateship.ajaxUrl,
			type: 'POST',
			data: {
				action: 'crateship_get_export_progress',
				nonce: $('#crateship_export_nonce_field').val(),
				session_id: sessionId
			},
			success: function(response) {
				console.log('[Crateship] Progress:', response.data.files_processed, '/', response.data.total_files);
				
				if (response.success) {
					var percentage = response.data.percentage || 0;
					var filesProcessed = response.data.files_processed || 0;
					var totalFiles = response.data.total_files || 0;
					var phase = response.data.phase || 'export';
					var finished = response.data.finished || false;

					updateProgress(percentage, 'in_progress', phase, filesProcessed, totalFiles);

					if (finished !== true) {
						// Export not complete, schedule next poll after 2 seconds
						console.log('[Crateship] Scheduling next poll in 2000ms');
						exportPollingTimer = setTimeout(function() {
							exportPollingActive = false;
							pollExportProgress(sessionId);
						}, 2000);
					} else {
						// Export complete
						console.log('[Crateship] Export completed');
						exportPollingActive = false;
						exportPollingTimer = null;
						if (response.data.download_url) {
							showDownloadButton(response.data.download_url);
						}
					}
				} else {
					// Server returned error, retry after delay
					console.error('[Crateship] Server error:', response.data.message);
					console.log('[Crateship] Retrying export progress check...');
					exportPollingTimer = setTimeout(function() {
						exportPollingActive = false;
						pollExportProgress(sessionId);
					}, 5000);
				}
			},
			error: function(xhr, status, error) {
				console.error('[Crateship] Progress polling failed:', error);
				console.log('[Crateship] Retrying export progress check...');
				// Network error, retry after delay
				exportPollingTimer = setTimeout(function() {
					exportPollingActive = false;
					pollExportProgress(sessionId);
				}, 5000);
			}
		});
	}

	function updateProgress(percentage, status, phase, filesProcessed, totalFiles) {
		$('#export-progress-fill').css('width', percentage + '%');
		$('#export-progress-text').text(percentage + '%');
		
		var message = 'Export in progress...';
		if (phase) {
			message = 'Processing: ' + phase;
		}
		if (filesProcessed !== undefined && totalFiles !== undefined && totalFiles > 0) {
			message += ' (' + filesProcessed + ' / ' + totalFiles + ' files)';
		}
		
		$('#export-progress-status p').text(message);

		if (status === 'completed') {
			$('#export-progress-status p').text('Export completed successfully!');
		}
	}

	function showDownloadButton(downloadUrl) {
		$('#export-progress-details').html(
			'<a href="' + downloadUrl + '" class="button button-primary" download>Download Migration Package</a>'
		);
	}

	function showError(message) {
		$('#export-progress-status p').text('Error: ' + message);
		$('#export-progress-status').addClass('notice-error');
	}
});
<?php wp_add_inline_script( 'crateship-admin', ob_get_clean() ); ?>
