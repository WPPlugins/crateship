<?php
/**
 * SettingsController
 *
 * Settings page controller.
 *
 * @package Crateship\Controllers\Admin
 */

namespace Crateship\Controllers\Admin;

use Crateship\Core\Plugin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SettingsController Class
 */
class SettingsController {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Settings errors.
	 *
	 * @var array
	 */
	private $errors = array();

	/**
	 * Settings notices.
	 *
	 * @var array
	 */
	private $notices = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Initialize the controller.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_init', array( $this, 'handle_settings_save' ) );
	}

	/**
	 * Handle settings save.
	 *
	 * @return void
	 */
	public function handle_settings_save() {
		// Check if this is a settings save request.
		if ( ! isset( $_POST['crateship_action'] ) || 'save_settings' !== $_POST['crateship_action'] ) {
			return;
		}

		// Verify nonce.
		if ( ! isset( $_POST['crateship_settings_nonce_field'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['crateship_settings_nonce_field'] ) ), 'crateship_settings_nonce' ) ) {
			$this->add_notice( 'error', esc_html__( 'Security check failed. Please try again.', 'crateship' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			$this->add_notice( 'error', esc_html__( 'You do not have permission to save settings.', 'crateship' ) );
			return;
		}

		// Sanitize and save settings.
		$settings = $this->sanitize_settings( $_POST );
		$this->save_settings( $settings );
	}

	/**
	 * Sanitize settings.
	 *
	 * @param array $raw_data Raw POST data.
	 * @return array Sanitized settings.
	 */
	private function sanitize_settings( $raw_data ) {
		$sanitized = array();

		// General settings.
		$sanitized['show_admin_notices'] = isset( $raw_data['show_admin_notices'] ) ? 1 : 0;
		$sanitized['admin_menu_position'] = isset( $raw_data['admin_menu_position'] ) ? absint( $raw_data['admin_menu_position'] ) : 30;

		// Processing settings.
		$sanitized['background_processing'] = isset( $raw_data['background_processing'] ) ? 1 : 0;
		$sanitized['chunk_size'] = isset( $raw_data['chunk_size'] ) ? absint( $raw_data['chunk_size'] ) : 100;
		$sanitized['memory_limit'] = isset( $raw_data['memory_limit'] ) ? absint( $raw_data['memory_limit'] ) * 1048576 : 268435456; // Convert MB to bytes.
		$sanitized['max_execution_time'] = isset( $raw_data['max_execution_time'] ) ? absint( $raw_data['max_execution_time'] ) : 300;

		// Storage settings.
		$sanitized['storage_type'] = isset( $raw_data['storage_type'] ) && in_array( $raw_data['storage_type'], array( 'local', 'cloud' ), true ) ? sanitize_text_field( $raw_data['storage_type'] ) : 'local';
		$sanitized['temp_storage_retention'] = isset( $raw_data['temp_storage_retention'] ) ? absint( $raw_data['temp_storage_retention'] ) * 3600 : 86400; // Convert hours to seconds.

		// Logging settings.
		$sanitized['log_level'] = isset( $raw_data['log_level'] ) && in_array( $raw_data['log_level'], array( 'debug', 'info', 'warning', 'error' ), true ) ? sanitize_text_field( $raw_data['log_level'] ) : 'info';
		$sanitized['log_retention_days'] = isset( $raw_data['log_retention_days'] ) ? absint( $raw_data['log_retention_days'] ) : 30;
		$sanitized['enable_debug_log'] = isset( $raw_data['enable_debug_log'] ) ? 1 : 0;

		// Validate settings.
		$this->validate_settings( $sanitized );

		return $sanitized;
	}

	/**
	 * Validate settings.
	 *
	 * @param array $settings Settings to validate.
	 * @return void
	 */
	private function validate_settings( &$settings ) {
		// Validate menu position.
		if ( $settings['admin_menu_position'] < 1 || $settings['admin_menu_position'] > 100 ) {
			$this->errors[] = esc_html__( 'Menu position must be between 1 and 100.', 'crateship' );
			$settings['admin_menu_position'] = 30;
		}

		// Validate chunk size.
		if ( $settings['chunk_size'] < 10 || $settings['chunk_size'] > 1000 ) {
			$this->errors[] = esc_html__( 'Chunk size must be between 10 and 1000.', 'crateship' );
			$settings['chunk_size'] = 100;
		}

		// Validate memory limit.
		if ( $settings['memory_limit'] < 67108864 || $settings['memory_limit'] > 1073741824 ) { // 64MB to 1GB.
			$this->errors[] = esc_html__( 'Memory limit must be between 64MB and 1GB.', 'crateship' );
			$settings['memory_limit'] = 268435456; // 256MB.
		}

		// Validate execution time.
		if ( $settings['max_execution_time'] < 30 || $settings['max_execution_time'] > 3600 ) {
			$this->errors[] = esc_html__( 'Max execution time must be between 30 and 3600 seconds.', 'crateship' );
			$settings['max_execution_time'] = 300;
		}

		// Validate temp storage retention.
		if ( $settings['temp_storage_retention'] < 3600 || $settings['temp_storage_retention'] > 604800 ) { // 1 hour to 7 days.
			$this->errors[] = esc_html__( 'Temp storage retention must be between 1 and 168 hours.', 'crateship' );
			$settings['temp_storage_retention'] = 86400; // 24 hours.
		}

		// Validate log retention.
		if ( $settings['log_retention_days'] < 1 || $settings['log_retention_days'] > 365 ) {
			$this->errors[] = esc_html__( 'Log retention must be between 1 and 365 days.', 'crateship' );
			$settings['log_retention_days'] = 30;
		}
	}

	/**
	 * Save settings.
	 *
	 * @param array $settings Settings to save.
	 * @return void
	 */
	private function save_settings( $settings ) {
		foreach ( $settings as $key => $value ) {
			crateship_update_option( $key, $value );
		}

		if ( empty( $this->errors ) ) {
			$this->add_notice( 'success', esc_html__( 'Settings saved successfully.', 'crateship' ) );
		} else {
			$this->add_notice( 'warning', esc_html__( 'Settings saved with some errors. Please review the errors below.', 'crateship' ) );
		}
	}

	/**
	 * Get settings options.
	 *
	 * @return array
	 */
	public function get_options() {
		return array(
			// General.
			'show_admin_notices'    => crateship_get_option( 'show_admin_notices', 1 ),
			'admin_menu_position'   => crateship_get_option( 'admin_menu_position', 30 ),

			// Processing.
			'background_processing' => crateship_get_option( 'background_processing', 1 ),
			'chunk_size'            => crateship_get_option( 'chunk_size', 100 ),
			'memory_limit'          => crateship_get_option( 'memory_limit', 268435456 ),
			'max_execution_time'    => crateship_get_option( 'max_execution_time', 300 ),

			// Storage.
			'storage_type'          => crateship_get_option( 'storage_type', 'local' ),
			'temp_storage_retention' => crateship_get_option( 'temp_storage_retention', 86400 ),

			// Logging.
			'log_level'             => crateship_get_option( 'log_level', 'info' ),
			'log_retention_days'    => crateship_get_option( 'log_retention_days', 30 ),
			'enable_debug_log'      => crateship_get_option( 'enable_debug_log', 0 ),
		);
	}

	/**
	 * Get errors.
	 *
	 * @return array
	 */
	public function get_errors() {
		return $this->errors;
	}

	/**
	 * Get notices.
	 *
	 * @return array
	 */
	public function get_notices() {
		return $this->notices;
	}

	/**
	 * Add notice.
	 *
	 * @param string $type Notice type (success, error, warning, info).
	 * @param string $message Notice message.
	 * @return void
	 */
	private function add_notice( $type, $message ) {
		$this->notices[] = array(
			'type'    => $type,
			'message' => $message,
		);
	}

	/**
	 * Get plugin instance.
	 *
	 * @return Plugin
	 */
	public function get_plugin() {
		return $this->plugin;
	}
}
