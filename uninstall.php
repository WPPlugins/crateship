<?php
/**
 * Uninstall Plugin
 *
 * This file is called when the plugin is uninstalled.
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Define constants if not already defined.
if ( ! defined( 'CRATESHIP_PLUGIN_DIR' ) ) {
	define( 'CRATESHIP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

// Load configuration files.
require_once CRATESHIP_PLUGIN_DIR . 'config/constants.php';
require_once CRATESHIP_PLUGIN_DIR . 'config/defaults.php';

/**
 * Clean up database tables.
 *
 * @return void
 */
function crateship_uninstall_tables() {
	global $wpdb;

	$tables = array(
		$wpdb->prefix . 'crateship_migrations',
		$wpdb->prefix . 'crateship_logs',
		$wpdb->prefix . 'crateship_progress',
	);

	foreach ( $tables as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}

/**
 * Clean up plugin options.
 *
 * @return void
 */
function crateship_uninstall_options() {
	global $wpdb;

	// Delete all plugin options with prefix.
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE 'crateship_%'"
	);
}

/**
 * Clean up scheduled cron jobs.
 *
 * @return void
 */
function crateship_uninstall_cron() {
	wp_clear_scheduled_hook( 'crateship_cleanup_temp_storage' );
	wp_clear_scheduled_hook( 'crateship_rotate_logs' );
	wp_clear_scheduled_hook( 'crateship_process_background_job' );
}

/**
 * Clean up temporary storage.
 *
 * @return void
 */
function crateship_uninstall_temp_storage() {
	$temp_dir = CRATESHIP_DATA_DIR . 'temp';

	if ( is_dir( $temp_dir ) ) {
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $temp_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $temp_dir );
	}
}

/**
 * Clean up log files.
 *
 * @return void
 */
function crateship_uninstall_logs() {
	$log_dir = CRATESHIP_DATA_DIR . 'logs';

	if ( is_dir( $log_dir ) ) {
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $log_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $log_dir );
	}
}

/**
 * Run uninstall cleanup.
 *
 * @return void
 */
function crateship_uninstall() {
	// Check if user has permission.
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	// Clean up database tables.
	crateship_uninstall_tables();

	// Clean up plugin options.
	crateship_uninstall_options();

	// Clean up scheduled cron jobs.
	crateship_uninstall_cron();

	// Clean up temporary storage.
	crateship_uninstall_temp_storage();

	// Clean up log files.
	crateship_uninstall_logs();
}

// Run uninstall.
crateship_uninstall();
