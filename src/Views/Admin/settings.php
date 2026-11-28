<?php
/**
 * Settings Page Template
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var \Crateship\Controllers\Admin\SettingsController $controller */
$controller = $view_args['controller'] ?? null;

$options = $controller ? $controller->get_options() : array();
$errors = $controller ? $controller->get_errors() : array();
$notices = $controller ? $controller->get_notices() : array();
?>

<div class="wrap crateship-settings">
	<h1><?php esc_html_e( 'Settings', 'crateship' ); ?></h1>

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

	<form method="post" action="" enctype="multipart/form-data">
		<?php wp_nonce_field( 'crateship_settings_nonce', 'crateship_settings_nonce_field' ); ?>

		<input type="hidden" name="crateship_action" value="save_settings">

		<h2 class="nav-tab-wrapper">
			<a href="#general" class="nav-tab nav-tab-active"><?php esc_html_e( 'General', 'crateship' ); ?></a>
			<a href="#processing" class="nav-tab"><?php esc_html_e( 'Processing', 'crateship' ); ?></a>
			<a href="#storage" class="nav-tab"><?php esc_html_e( 'Storage', 'crateship' ); ?></a>
			<a href="#logging" class="nav-tab"><?php esc_html_e( 'Logging', 'crateship' ); ?></a>
		</h2>

		<div id="general" class="settings-section">
			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="show_admin_notices"><?php esc_html_e( 'Show Admin Notices', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="show_admin_notices" 
							name="show_admin_notices" 
							value="1" 
							<?php checked( isset( $options['show_admin_notices'] ) ? $options['show_admin_notices'] : 1, 1 ); ?>>
						<p class="description"><?php esc_html_e( 'Display admin notices for migration events.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="admin_menu_position"><?php esc_html_e( 'Menu Position', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="number" 
							id="admin_menu_position" 
							name="admin_menu_position" 
							value="<?php echo esc_attr( isset( $options['admin_menu_position'] ) ? $options['admin_menu_position'] : 30 ); ?>" 
							min="1" 
							max="100">
						<p class="description"><?php esc_html_e( 'Position of the admin menu in the sidebar.', 'crateship' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<div id="processing" class="settings-section" style="display: none;">
			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="background_processing"><?php esc_html_e( 'Background Processing', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="background_processing" 
							name="background_processing" 
							value="1" 
							<?php checked( isset( $options['background_processing'] ) ? $options['background_processing'] : 1, 1 ); ?>>
						<p class="description"><?php esc_html_e( 'Enable background processing for large migrations.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="chunk_size"><?php esc_html_e( 'Chunk Size', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="number" 
							id="chunk_size" 
							name="chunk_size" 
							value="<?php echo esc_attr( isset( $options['chunk_size'] ) ? $options['chunk_size'] : 100 ); ?>" 
							min="10" 
							max="1000">
						<p class="description"><?php esc_html_e( 'Number of items to process per batch.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="memory_limit"><?php esc_html_e( 'Memory Limit (MB)', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="number" 
							id="memory_limit" 
							name="memory_limit" 
							value="<?php echo esc_attr( isset( $options['memory_limit'] ) ? (int) ( $options['memory_limit'] / 1048576 ) : 256 ); ?>" 
							min="64" 
							max="1024">
						<p class="description"><?php esc_html_e( 'Memory limit for processing operations.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="max_execution_time"><?php esc_html_e( 'Max Execution Time (seconds)', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="number" 
							id="max_execution_time" 
							name="max_execution_time" 
							value="<?php echo esc_attr( isset( $options['max_execution_time'] ) ? $options['max_execution_time'] : 300 ); ?>" 
							min="30" 
							max="3600">
						<p class="description"><?php esc_html_e( 'Maximum execution time for processing operations.', 'crateship' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<div id="storage" class="settings-section" style="display: none;">
			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="storage_type"><?php esc_html_e( 'Storage Type', 'crateship' ); ?></label>
					</th>
					<td>
						<select id="storage_type" name="storage_type">
							<option value="local" <?php selected( isset( $options['storage_type'] ) ? $options['storage_type'] : 'local', 'local' ); ?>>
								<?php esc_html_e( 'Local Storage', 'crateship' ); ?>
							</option>
							<option value="cloud" <?php selected( isset( $options['storage_type'] ) ? $options['storage_type'] : 'local', 'cloud' ); ?>>
								<?php esc_html_e( 'Cloud Storage', 'crateship' ); ?>
							</option>
						</select>
						<p class="description"><?php esc_html_e( 'Select the storage backend for migration packages.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="temp_storage_retention"><?php esc_html_e( 'Temp Storage Retention (hours)', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="number" 
							id="temp_storage_retention" 
							name="temp_storage_retention" 
							value="<?php echo esc_attr( isset( $options['temp_storage_retention'] ) ? (int) ( $options['temp_storage_retention'] / 3600 ) : 24 ); ?>" 
							min="1" 
							max="168">
						<p class="description"><?php esc_html_e( 'How long to retain temporary files.', 'crateship' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<div id="logging" class="settings-section" style="display: none;">
			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="log_level"><?php esc_html_e( 'Log Level', 'crateship' ); ?></label>
					</th>
					<td>
						<select id="log_level" name="log_level">
							<option value="debug" <?php selected( isset( $options['log_level'] ) ? $options['log_level'] : 'info', 'debug' ); ?>>
								<?php esc_html_e( 'Debug', 'crateship' ); ?>
							</option>
							<option value="info" <?php selected( isset( $options['log_level'] ) ? $options['log_level'] : 'info', 'info' ); ?>>
								<?php esc_html_e( 'Info', 'crateship' ); ?>
							</option>
							<option value="warning" <?php selected( isset( $options['log_level'] ) ? $options['log_level'] : 'info', 'warning' ); ?>>
								<?php esc_html_e( 'Warning', 'crateship' ); ?>
							</option>
							<option value="error" <?php selected( isset( $options['log_level'] ) ? $options['log_level'] : 'info', 'error' ); ?>>
								<?php esc_html_e( 'Error', 'crateship' ); ?>
							</option>
						</select>
						<p class="description"><?php esc_html_e( 'Minimum log level to record.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="log_retention_days"><?php esc_html_e( 'Log Retention (days)', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="number" 
							id="log_retention_days" 
							name="log_retention_days" 
							value="<?php echo esc_attr( isset( $options['log_retention_days'] ) ? $options['log_retention_days'] : 30 ); ?>" 
							min="1" 
							max="365">
						<p class="description"><?php esc_html_e( 'How long to retain log files.', 'crateship' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="enable_debug_log"><?php esc_html_e( 'Enable Debug Log', 'crateship' ); ?></label>
					</th>
					<td>
						<input type="checkbox" 
							id="enable_debug_log" 
							name="enable_debug_log" 
							value="1" 
							<?php checked( isset( $options['enable_debug_log'] ) ? $options['enable_debug_log'] : 0, 1 ); ?>>
						<p class="description"><?php esc_html_e( 'Enable detailed debug logging.', 'crateship' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<?php submit_button( esc_html__( 'Save Settings', 'crateship' ), 'primary', 'submit_settings' ); ?>
	</form>
</div>

<?php ob_start(); ?>
jQuery(document).ready(function($) {
	$('.nav-tab').on('click', function(e) {
		e.preventDefault();
		
		// Remove active class from all tabs
		$('.nav-tab').removeClass('nav-tab-active');
		
		// Add active class to clicked tab
		$(this).addClass('nav-tab-active');
		
		// Hide all sections
		$('.settings-section').hide();
		
		// Show selected section
		var target = $(this).attr('href');
		$(target).show();
	});
});
<?php wp_add_inline_script( 'crateship-admin', ob_get_clean() ); ?>
