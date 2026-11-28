<?php
/**
 * Plugin Default Configuration
 *
 * This file defines default plugin settings and options.
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default plugin options.
 *
 * @return array
 */
function crateship_get_default_options() {
	return array(
		// General settings.
		'version'                    => CRATESHIP_VERSION,
		'installed'                  => false,
		'first_activation'           => true,

		// Processing settings.
		'memory_limit'              => CRATESHIP_MEMORY_LIMIT,
		'max_execution_time'         => CRATESHIP_MAX_EXECUTION_TIME,
		'chunk_size'                => CRATESHIP_CHUNK_SIZE,
		'background_processing'    => true,

		// Storage settings.
		'storage_type'              => 'local',
		'temp_storage_retention'    => 86400, // 24 hours in seconds.

		// Logging settings.
		'log_level'                 => 'info',
		'log_retention_days'        => 30,
		'enable_debug_log'          => false,

		// Security settings.
		'enable_encryption'         => false,
		'token_expiry'              => 3600, // 1 hour in seconds.

		// Progress settings.
		'progress_update_interval'  => 5, // seconds.
		'enable_realtime_progress'  => true,

		// UI settings.
		'admin_menu_position'      => 30,
		'show_admin_notices'       => true,
	);
}

/**
 * Get default option value.
 *
 * @param string $key Option key.
 * @return mixed
 */
function crateship_get_default_option( $key ) {
	$defaults = crateship_get_default_options();
	return isset( $defaults[ $key ] ) ? $defaults[ $key ] : null;
}

/**
 * Get plugin option with fallback to default.
 *
 * @param string $key Option key.
 * @param mixed  $default Default value if option not found.
 * @return mixed
 */
function crateship_get_option( $key, $default = null ) {
	$value = get_option( 'crateship_' . $key );

	if ( false === $value ) {
		$default_value = crateship_get_default_option( $key );
		return null !== $default_value ? $default_value : $default;
	}

	return $value;
}

/**
 * Update plugin option.
 *
 * @param string $key Option key.
 * @param mixed  $value Option value.
 * @return bool
 */
function crateship_update_option( $key, $value ) {
	return update_option( 'crateship_' . $key, $value );
}

/**
 * Delete plugin option.
 *
 * @param string $key Option key.
 * @return bool
 */
function crateship_delete_option( $key ) {
	return delete_option( 'crateship_' . $key );
}
