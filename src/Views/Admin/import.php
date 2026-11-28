<?php
/**
 * Import Page Template
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var \Crateship\Controllers\Admin\ImportController $controller */
$controller = $view_args['controller'] ?? null;

$errors = $controller ? $controller->get_errors() : array();
$notices = $controller ? $controller->get_notices() : array();
?>

<div class="wrap crateship-import">
	<h1><?php esc_html_e( 'Import', 'crateship' ); ?></h1>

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
		<h2><?php esc_html_e( 'Import Migration Package', 'crateship' ); ?></h2>
		<p><?php esc_html_e( 'Upload a migration package ZIP file to restore your WordPress site.', 'crateship' ); ?></p>

		<form method="post" action="" enctype="multipart/form-data">
			<?php wp_nonce_field( 'crateship_upload', 'crateship_nonce' ); ?>

			<input type="hidden" name="crateship_action" value="start_import">

			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="migration_file"><?php esc_html_e( 'Migration Package', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="file" 
							id="migration_file" 
							name="migration_file" 
							accept=".zip"
							required>
						<p class="description"><?php esc_html_e( 'Select a migration package ZIP file created by Crateship.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="conflict_strategy"><?php esc_html_e( 'Conflict Resolution', 'crateship' ); ?></label>
					</th>
					<td>
						<select id="conflict_strategy" name="conflict_strategy">
							<option value="overwrite"><?php esc_html_e( 'Overwrite existing files', 'crateship' ); ?></option>
							<option value="skip"><?php esc_html_e( 'Skip existing files', 'crateship' ); ?></option>
							<option value="rename"><?php esc_html_e( 'Rename conflicting files', 'crateship' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'How to handle files that already exist on the destination. "Overwrite" is recommended for migrations and for re-running an import after a previous attempt.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="restore_database"><?php esc_html_e( 'Restore Database', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="restore_database" 
							name="restore_database" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Restore the WordPress database from the package.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="restore_files"><?php esc_html_e( 'Restore Files', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="restore_files" 
							name="restore_files" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Restore WordPress files (uploads, themes, plugins) from the package.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="preserve_timestamps"><?php esc_html_e( 'Preserve Timestamps', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="preserve_timestamps" 
							name="preserve_timestamps" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Preserve original file modification times.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="preserve_permissions"><?php esc_html_e( 'Preserve Permissions', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="preserve_permissions" 
							name="preserve_permissions" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Preserve original file permissions where possible.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="verify_integrity"><?php esc_html_e( 'Verify Integrity', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="verify_integrity" 
							name="verify_integrity" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Verify package integrity before importing.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="cleanup_after_import"><?php esc_html_e( 'Cleanup After Import', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="cleanup_after_import" 
							name="cleanup_after_import" 
							value="1" 
							checked>
						<p class="description"><?php esc_html_e( 'Remove temporary files after successful import.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="perform_search_replace"><?php esc_html_e( 'Update Site URL', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox"
							id="perform_search_replace"
							name="perform_search_replace"
							value="1"
							checked>
						<p class="description"><?php esc_html_e( 'Rewrite the old site URL to this site\'s URL throughout the database (including inside serialized data). Required when importing a package exported from a different domain — without this, links, images, and the homepage will keep pointing at the old site.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr id="search-replace-urls-row">
					<th scope="row">
						<label for="old_site_url"><?php esc_html_e( 'Old Site URL', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="url"
							id="old_site_url"
							name="old_site_url"
							class="regular-text"
							placeholder="https://old-site.example.com">
						<p class="description"><?php esc_html_e( 'The URL of the site the package was exported from. Leave blank to auto-detect from the package.', 'crateship' ); ?></p>
						<br>
						<label for="new_site_url"><?php esc_html_e( 'New Site URL', 'crateship' ); ?></label><br>
						<input type="url"
							id="new_site_url"
							name="new_site_url"
							class="regular-text"
							value="<?php echo esc_attr( home_url() ); ?>">
						<p class="description"><?php esc_html_e( 'This site\'s current URL. Defaults to this site\'s address.', 'crateship' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( esc_html__( 'Start Import', 'crateship' ), 'primary', 'submit_import' ); ?>
		</form>
	</div>

	<div class="card" id="import-progress-container" style="display: none;">
		<h2><?php esc_html_e( 'Import Progress', 'crateship' ); ?></h2>
		<div class="progress-bar-container">
			<div class="progress-bar">
				<div class="progress-fill" id="import-progress-fill" style="width: 0%;"></div>
			</div>
			<div class="progress-text" id="import-progress-text">0%</div>
		</div>
		<div class="progress-status" id="import-progress-status">
			<p><?php esc_html_e( 'Preparing import...', 'crateship' ); ?></p>
		</div>
		<div class="progress-details" id="import-progress-details"></div>
	</div>
</div>

<?php ob_start(); ?>
jQuery(document).ready(function($) {
	console.log('[Crateship] Import page loaded');
	
	var uploadSessionId = null;
	var serverChunkSize = 1024 * 1024;
	var uploadPollingTimer = null;
	var uploadPollingActive = false;

	// Intercept form submission
	$('form').on('submit', function(e) {
		e.preventDefault();
		
		var fileInput = $('#migration_file')[0];
		if (!fileInput.files || fileInput.files.length === 0) {
			showError('Please select a migration package file.');
			return;
		}
		
		var file = fileInput.files[0];
		var fileSize = file.size;
		// Provisional values only; the server decides the real chunk size from its PHP limits.
		var chunkSize = 1024 * 1024;
		var totalChunks = Math.ceil(fileSize / chunkSize);
		
		console.log('[Crateship] Starting upload:', file.name, 'Size:', fileSize, 'Chunks:', totalChunks);
		
		// Show progress container immediately
		$('#import-progress-container').show();
		$('#submit_import').prop('disabled', true);
		updateProgress(0, 'Preparing upload...');
		
		// Initialize chunked upload
		initializeUpload(file.name, fileSize, totalChunks, chunkSize);
	});

	function initializeUpload(fileName, fileSize, totalChunks, chunkSize) {
		updateProgress(0, 'Initializing upload...');
		
		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'crateship_upload_init',
				nonce: $('#crateship_nonce').val(),
				file_name: fileName,
				file_size: fileSize,
				total_chunks: totalChunks
			},
			success: function(response) {
				if (response.success) {
					uploadSessionId = response.data.upload_id;
					// Server-authoritative chunk size/count (works with any upload_max_filesize, e.g. 2MB hosts).
					serverChunkSize = parseInt(response.data.chunk_size, 10) || chunkSize;
					totalChunks = parseInt(response.data.chunks_total, 10) || Math.ceil(fileSize / serverChunkSize);
					console.log('[Crateship] Upload initialized:', uploadSessionId, 'chunk', serverChunkSize, 'x', totalChunks);
					
					// Start chunked upload
					uploadChunks(0, totalChunks, 0);
				} else {
					// Hide progress container on error
					$('#import-progress-container').hide();
					showError(response.data.message || 'Upload initialization failed');
					$('#submit_import').prop('disabled', false);
				}
			},
			error: function(xhr, status, error) {
				// Hide progress container on error
				$('#import-progress-container').hide();
				showError('Upload initialization failed: ' + error);
				$('#submit_import').prop('disabled', false);
			}
		});
	}

	function uploadChunks(chunkIndex, totalChunks, attempt) {
		attempt = attempt || 0;
		if (chunkIndex >= totalChunks) {
			// All chunks uploaded, complete upload
			completeUpload();
			return;
		}

		var fileInput = $('#migration_file')[0];
		var file = fileInput.files[0];
		var chunkSize = serverChunkSize;
		var start = chunkIndex * chunkSize;
		var end = Math.min(start + chunkSize, file.size);
		var chunk = file.slice(start, end);

		var formData = new FormData();
		formData.append('action', 'crateship_upload_chunk');
		formData.append('nonce', $('#crateship_nonce').val());
		formData.append('upload_id', uploadSessionId);
		formData.append('chunk_index', chunkIndex);
		formData.append('total_chunks', totalChunks);
		formData.append('chunk', chunk);

		updateProgress(Math.round((chunkIndex / totalChunks) * 50), 'Uploading chunk ' + (chunkIndex + 1) + ' of ' + totalChunks);

		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: formData,
			processData: false,
			contentType: false,
			success: function(response) {
				if (response.success) {
					uploadChunks(chunkIndex + 1, totalChunks, 0);
				} else if (response.data && typeof response.data.next_chunk !== 'undefined') {
					uploadChunks(parseInt(response.data.next_chunk, 10), totalChunks, 0);
				} else {
					showError((response.data && response.data.message) || 'Chunk upload failed');
					$('#submit_import').prop('disabled', false);
				}
			},
			error: function(xhr, status, error) {
				// Retry transient failures (timeouts, 502/503/504, dropped connections) with backoff.
				if (attempt < 4) {
					updateProgress(Math.round((chunkIndex / totalChunks) * 50), 'Retrying chunk ' + (chunkIndex + 1) + ' (' + (attempt + 1) + '/4)...');
					setTimeout(function() { uploadChunks(chunkIndex, totalChunks, attempt + 1); }, 1000 * Math.pow(2, attempt));
					return;
				}
				showError('Chunk upload failed after retries: ' + (error || status) + (xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : ''));
				$('#submit_import').prop('disabled', false);
			}
		});
	}

	function completeUpload() {
		updateProgress(60, 'Finalizing upload...');
		
		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'crateship_upload_complete',
				nonce: $('#crateship_nonce').val(),
				upload_id: uploadSessionId
			},
			success: function(response) {
				if (response.success) {
					console.log('[Crateship] Upload complete, starting restore');
					startRestore();
				} else {
					showError(response.data.message || 'Upload completion failed');
					$('#submit_import').prop('disabled', false);
				}
			},
			error: function(xhr, status, error) {
				showError('Upload completion failed: ' + error);
				$('#submit_import').prop('disabled', false);
			}
		});
	}

	function startRestore() {
		updateProgress(70, 'Starting restore...');
		
		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'crateship_restore',
				nonce: $('#crateship_nonce').val(),
				upload_id: uploadSessionId,
				perform_search_replace: $('#perform_search_replace').is(':checked') ? 1 : 0,
				old_site_url: $('#old_site_url').val(),
				new_site_url: $('#new_site_url').val(),
				conflict_strategy: $('#conflict_strategy').val()
			},
			success: function(response) {
				if (response.success) {
					updateProgress(100, 'Import completed successfully!');
					showSuccess('Migration package imported successfully.');
					console.log('[Crateship] Restore completed:', response.data);
				} else {
					showError(response.data.message || 'Restore failed');
					$('#submit_import').prop('disabled', false);
				}
			},
			error: function(xhr, status, error) {
				showError('Restore failed: ' + error);
				$('#submit_import').prop('disabled', false);
			}
		});
	}

	function updateProgress(percentage, status) {
		$('#import-progress-fill').css('width', percentage + '%');
		$('#import-progress-text').text(percentage + '%');
		$('#import-progress-status p').text(status);
	}

	function showSuccess(message) {
		$('#import-progress-status p').text(message);
		$('#import-progress-status').addClass('notice-success');
		$('#import-progress-status').removeClass('notice-error');
	}

	function showError(message) {
		$('#import-progress-status p').text('Error: ' + message);
		$('#import-progress-status').addClass('notice-error');
		$('#import-progress-status').removeClass('notice-success');
	}
});
<?php wp_add_inline_script( 'crateship-admin', ob_get_clean() ); ?>

