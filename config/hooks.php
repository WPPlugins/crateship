<?php
/**
 * Plugin Hooks Configuration
 *
 * This file defines WordPress hooks and filters used by the plugin.
 *
 * @package Crateship
 */


// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register plugin hooks.
 *
 * @return void
 */
function crateship_register_hooks() {
	// Admin hooks.
	add_action( 'admin_menu', 'crateship_admin_menu' );
	add_action( 'admin_init', 'crateship_admin_init' );
	add_action( 'admin_enqueue_scripts', 'crateship_admin_enqueue_scripts' );

	// AJAX hooks.
	add_action( 'wp_ajax_crateship_get_progress', 'crateship_ajax_get_progress' );
	add_action( 'wp_ajax_crateship_cancel_migration', 'crateship_ajax_cancel_migration' );
	add_action( 'wp_ajax_crateship_upload_init', 'crateship_ajax_upload_init' );
	add_action( 'wp_ajax_crateship_upload_chunk', 'crateship_ajax_upload_chunk' );
	add_action( 'wp_ajax_crateship_upload_complete', 'crateship_ajax_upload_complete' );
	add_action( 'wp_ajax_crateship_upload_resume', 'crateship_ajax_upload_resume' );
	add_action( 'wp_ajax_crateship_chunk_init', 'crateship_ajax_chunk_init' );
	add_action( 'wp_ajax_crateship_chunk_upload', 'crateship_ajax_chunk_upload' );
	add_action( 'wp_ajax_crateship_chunk_complete', 'crateship_ajax_chunk_complete' );
	add_action( 'wp_ajax_crateship_chunk_verify', 'crateship_ajax_chunk_verify' );
	add_action( 'wp_ajax_crateship_chunk_resume', 'crateship_ajax_chunk_resume' );
	add_action( 'wp_ajax_crateship_start_progress', 'crateship_ajax_start_progress' );
	add_action( 'wp_ajax_crateship_update_progress', 'crateship_ajax_update_progress' );
	add_action( 'wp_ajax_crateship_complete_progress', 'crateship_ajax_complete_progress' );
	add_action( 'wp_ajax_crateship_cancel_progress', 'crateship_ajax_cancel_progress' );

	// Export AJAX hooks - instantiate controller dynamically
	add_action( 'wp_ajax_crateship_start_export', function() {
		$plugin = crateship();
		$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
		$export_controller->handle_start_export();
	} );

	// Export progress polling hooks
	add_action( 'wp_ajax_crateship_get_export_progress', function() {
		$plugin = crateship();
		$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
		$export_controller->handle_get_export_progress();
	} );

	// Export continuation hooks
	add_action( 'wp_ajax_crateship_continue_export', function() {
		$plugin = crateship();
		$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
		$export_controller->handle_continue_export();
	} );

	add_action( 'wp_ajax_crateship_cancel_export', 'crateship_ajax_cancel_export' );
	add_action( 'wp_ajax_crateship_export_health', 'crateship_ajax_export_health' );

	// REST API hooks.
	add_action( 'rest_api_init', 'crateship_register_rest_routes' );

	// Cron hooks.
	add_action( 'crateship_process_background_job', 'crateship_process_background_job' );
	add_action( 'crateship_cleanup_temp_storage', 'crateship_cleanup_temp_storage' );
	add_action( 'crateship_rotate_logs', 'crateship_rotate_logs' );

	// Plugin lifecycle hooks.
	add_action( 'crateship_activate', 'crateship_on_activate' );
	add_action( 'crateship_deactivate', 'crateship_on_deactivate' );
}

/**
 * Admin menu hook callback.
 *
 * @return void
 */
function crateship_admin_menu() {
	// This will be handled by AdminMenu class.
	do_action( 'crateship_register_admin_menu' );
}

/**
 * Admin init hook callback.
 *
 * @return void
 */
function crateship_admin_init() {
	// Register settings.
	register_setting(
		'crateship_settings',
		'crateship_options',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'crateship_sanitize_options',
			'default'           => array(),
		)
	);
}

/**
 * Sanitize the plugin options array.
 *
 * @param mixed $value Raw value.
 * @return array
 */
function crateship_sanitize_options( $value ) {
	$clean = array();
	if ( ! is_array( $value ) ) {
		return $clean;
	}
	foreach ( $value as $key => $item ) {
		$key = sanitize_key( $key );
		if ( is_array( $item ) ) {
			$clean[ $key ] = array_map( 'sanitize_text_field', $item );
		} elseif ( is_numeric( $item ) ) {
			$clean[ $key ] = $item + 0;
		} else {
			$clean[ $key ] = sanitize_text_field( (string) $item );
		}
	}
	return $clean;
}

/**
 * Admin enqueue scripts hook callback.
 *
 * @param string $hook Current admin page hook.
 * @return void
 */
function crateship_admin_enqueue_scripts( $hook ) {
	// Only load on plugin admin pages.
	if ( strpos( $hook, 'crateship' ) === false ) {
		return;
	}

	wp_enqueue_style(
		'crateship-admin',
		CRATESHIP_ASSETS_URL . 'css/admin.css',
		array(),
		CRATESHIP_VERSION
	);

	wp_enqueue_script(
		'crateship-admin',
		CRATESHIP_ASSETS_URL . 'js/admin.js',
		array( 'jquery' ),
		CRATESHIP_VERSION,
		true
	);

	wp_localize_script(
		'crateship-admin',
		'crateship',
		array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'restUrl'  => rest_url( 'crateship/v1' ),
			'nonce'    => wp_create_nonce( 'crateship' ),
			'version'  => CRATESHIP_VERSION,
		)
	);
}

/**
 * AJAX get progress callback.
 *
 * @return void
 */
function crateship_ajax_get_progress() {
	check_ajax_referer( 'crateship', 'nonce' );

	if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
	}

	// Progress tracking will be implemented in Phase 5.
	wp_send_json_success( array( 'progress' => 0 ) );
}

/**
 * AJAX cancel migration callback.
 *
 * @return void
 */
function crateship_ajax_cancel_migration() {
	check_ajax_referer( 'crateship', 'nonce' );

	if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
	}

	// Migration cancellation will be implemented in Phase 10.
	wp_send_json_success( array( 'message' => 'Migration cancelled.' ) );
}

/**
 * AJAX upload init callback.
 *
 * @return void
 */
function crateship_ajax_upload_init() {
	$plugin = crateship();
	$upload_manager = new \Crateship\Controllers\Ajax\UploadManager( $plugin );
	$upload_manager->handle_upload_init();
}

/**
 * AJAX upload chunk callback.
 *
 * @return void
 */
function crateship_ajax_upload_chunk() {
	$plugin = crateship();
	$upload_manager = new \Crateship\Controllers\Ajax\UploadManager( $plugin );
	$upload_manager->handle_chunk_upload();
}

/**
 * AJAX upload complete callback.
 *
 * @return void
 */
function crateship_ajax_upload_complete() {
	$plugin = crateship();
	$upload_manager = new \Crateship\Controllers\Ajax\UploadManager( $plugin );
	$upload_manager->handle_upload_complete();
}

/**
 * AJAX upload resume callback.
 *
 * @return void
 */
function crateship_ajax_upload_resume() {
	$plugin = crateship();
	$upload_manager = new \Crateship\Controllers\Ajax\UploadManager( $plugin );
	$upload_manager->handle_upload_resume();
}

/**
 * AJAX chunk init callback.
 *
 * @return void
 */
function crateship_ajax_chunk_init() {
	$plugin = crateship();
	$chunk_controller = new \Crateship\Controllers\Ajax\ChunkUploadController( $plugin );
	$chunk_controller->handle_chunk_init();
}

/**
 * AJAX chunk upload callback.
 *
 * @return void
 */
function crateship_ajax_chunk_upload() {
	$plugin = crateship();
	$chunk_controller = new \Crateship\Controllers\Ajax\ChunkUploadController( $plugin );
	$chunk_controller->handle_chunk_upload();
}

/**
 * AJAX chunk complete callback.
 *
 * @return void
 */
function crateship_ajax_chunk_complete() {
	$plugin = crateship();
	$chunk_controller = new \Crateship\Controllers\Ajax\ChunkUploadController( $plugin );
	$chunk_controller->handle_chunk_complete();
}

/**
 * AJAX chunk verify callback.
 *
 * @return void
 */
function crateship_ajax_chunk_verify() {
	$plugin = crateship();
	$chunk_controller = new \Crateship\Controllers\Ajax\ChunkUploadController( $plugin );
	$chunk_controller->handle_chunk_verify();
}

/**
 * AJAX chunk resume callback.
 *
 * @return void
 */
function crateship_ajax_chunk_resume() {
	$plugin = crateship();
	$chunk_controller = new \Crateship\Controllers\Ajax\ChunkUploadController( $plugin );
	$chunk_controller->handle_chunk_resume();
}

/**
 * AJAX start progress callback.
 *
 * @return void
 */
function crateship_ajax_start_progress() {
	$plugin = crateship();
	$progress_controller = new \Crateship\Controllers\Ajax\ProgressController( $plugin );
	$progress_controller->handle_start_progress();
}

/**
 * AJAX update progress callback.
 *
 * @return void
 */
function crateship_ajax_update_progress() {
	$plugin = crateship();
	$progress_controller = new \Crateship\Controllers\Ajax\ProgressController( $plugin );
	$progress_controller->handle_update_progress();
}

/**
 * AJAX complete progress callback.
 *
 * @return void
 */
function crateship_ajax_complete_progress() {
	$plugin = crateship();
	$progress_controller = new \Crateship\Controllers\Ajax\ProgressController( $plugin );
	$progress_controller->handle_complete_progress();
}

/**
 * AJAX cancel progress callback.
 *
 * @return void
 */
function crateship_ajax_cancel_progress() {
	$plugin = crateship();
	$progress_controller = new \Crateship\Controllers\Ajax\ProgressController( $plugin );
	$progress_controller->handle_cancel_progress();
}

/**
 * AJAX start export callback.
 *
 * @return void
 */
function crateship_ajax_start_export() {
	crateship_debug_log( '[EXPORT HOOK] START EXPORT AJAX CALLBACK CALLED' );
	$plugin = crateship();
	$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
	$export_controller->handle_start_export();
	crateship_debug_log( '[EXPORT HOOK] END EXPORT AJAX CALLBACK' );
}

/**
 * AJAX get export progress callback.
 *
 * @return void
 */
function crateship_ajax_get_export_progress() {
	$plugin = crateship();
	$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
	$export_controller->handle_get_export_progress();
}

/**
 * AJAX cancel export callback.
 *
 * @return void
 */
function crateship_ajax_cancel_export() {
	$plugin = crateship();
	$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
	$export_controller->handle_cancel_export();
}

/**
 * AJAX export health callback.
 *
 * @return void
 */
function crateship_ajax_export_health() {
	$plugin = crateship();
	$export_controller = new \Crateship\Controllers\Ajax\ExportController( $plugin );
	$export_controller->handle_export_health();
}

/**
 * Register REST API routes.
 *
 * @return void
 */
function crateship_register_rest_routes() {
	// REST API endpoints will be implemented in Phase 12.
}

/**
 * Process background job callback.
 *
 * @param int $job_id Job ID.
 * @return void
 */
function crateship_process_background_job( $job_id ) {
	// Background processing will be implemented in Phase 6.
}

/**
 * Cleanup temp storage callback.
 *
 * @return void
 */
function crateship_cleanup_temp_storage() {
	// Storage cleanup will be implemented in Phase 2.
}

/**
 * Rotate logs callback.
 *
 * @return void
 */
function crateship_rotate_logs() {
	// Log rotation will be implemented in Phase 2.
}

/**
 * Plugin activation callback.
 *
 * @return void
 */
function crateship_on_activate() {
	// Set default options.
	$defaults = crateship_get_default_options();
	foreach ( $defaults as $key => $value ) {
		// Keep any setting the user has already saved; only fill in missing ones.
		if ( false === get_option( 'crateship_' . $key ) ) {
			crateship_update_option( $key, $value );
		}
	}

	// Create database tables (will be implemented in Phase 3).
	crateship_create_tables();

	// Schedule cron jobs.
	if ( ! wp_next_scheduled( 'crateship_cleanup_temp_storage' ) ) {
		wp_schedule_event( time(), 'daily', 'crateship_cleanup_temp_storage' );
	}

	if ( ! wp_next_scheduled( 'crateship_rotate_logs' ) ) {
		wp_schedule_event( time(), 'daily', 'crateship_rotate_logs' );
	}

}

/**
 * Plugin deactivation callback.
 *
 * @return void
 */
function crateship_on_deactivate() {
	// Clear scheduled cron jobs.
	wp_clear_scheduled_hook( 'crateship_cleanup_temp_storage' );
	wp_clear_scheduled_hook( 'crateship_rotate_logs' );
	wp_clear_scheduled_hook( 'crateship_process_background_job' );

}

/**
 * Create database tables.
 *
 * @return void
 */
function crateship_create_tables() {
	global $wpdb;

	$charset_collate = $wpdb->get_charset_collate();

	// Migrations table.
	$table_migrations = $wpdb->prefix . 'crateship_migrations';
	$sql_migrations = "CREATE TABLE {$table_migrations} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		uuid varchar(36) NOT NULL,
		type varchar(50) NOT NULL,
		status varchar(50) NOT NULL DEFAULT 'pending',
		source_url varchar(255) DEFAULT NULL,
		destination_url varchar(255) DEFAULT NULL,
		options longtext DEFAULT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		completed_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY uuid (uuid),
		KEY status (status),
		KEY type (type),
		KEY created_at (created_at)
	) $charset_collate;";

	// Logs table.
	$table_logs = $wpdb->prefix . 'crateship_logs';
	$sql_logs = "CREATE TABLE {$table_logs} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		migration_id bigint(20) unsigned DEFAULT NULL,
		level varchar(20) NOT NULL,
		message text NOT NULL,
		context longtext DEFAULT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY migration_id (migration_id),
		KEY level (level),
		KEY created_at (created_at)
	) $charset_collate;";

	// Progress table.
	$table_progress = $wpdb->prefix . 'crateship_progress';
	$sql_progress = "CREATE TABLE {$table_progress} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		migration_id bigint(20) unsigned NOT NULL,
		phase varchar(50) NOT NULL,
		total int(11) NOT NULL DEFAULT 0,
		completed int(11) NOT NULL DEFAULT 0,
		percentage decimal(5,2) NOT NULL DEFAULT 0.00,
		updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY migration_phase (migration_id, phase),
		KEY migration_id (migration_id)
	) $charset_collate;";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql_migrations );
	dbDelta( $sql_logs );
	dbDelta( $sql_progress );
}
