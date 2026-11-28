<?php
/**
 * Plugin
 *
 * Main plugin class providing singleton access.
 *
 * @package Crateship\Core
 */

namespace Crateship\Core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin Class
 */
class Plugin {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * Bootstrap instance.
	 *
	 * @var Bootstrap
	 */
	private $bootstrap;

	/**
	 * Whether the plugin is initialized.
	 *
	 * @var bool
	 */
	private $initialized = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->version = CRATESHIP_VERSION;
	}

	/**
	 * Initialize the plugin.
	 *
	 * @return void
	 */
	public function init() {
		if ( $this->initialized ) {
			return;
		}

		$this->bootstrap = new Bootstrap( $this );
		$this->bootstrap->init();

		$this->initialized = true;
	}

	/**
	 * Plugin activation.
	 *
	 * @return void
	 */
	public function activate() {
		// Check PHP version.
		if ( version_compare( PHP_VERSION, CRATESHIP_MIN_PHP, '<' ) ) {
			deactivate_plugins( CRATESHIP_PLUGIN_BASENAME );
			wp_die(
				sprintf(
					/* translators: %s: Minimum PHP version */
					esc_html__( 'Crateship requires PHP %s or higher.', 'crateship' ),
					esc_html( CRATESHIP_MIN_PHP )
				)
			);
		}

		// Check WordPress version.
		if ( version_compare( get_bloginfo( 'version' ), CRATESHIP_MIN_WP, '<' ) ) {
			deactivate_plugins( CRATESHIP_PLUGIN_BASENAME );
			wp_die(
				sprintf(
					/* translators: %s: Minimum WordPress version */
					esc_html__( 'Crateship requires WordPress %s or higher.', 'crateship' ),
					esc_html( CRATESHIP_MIN_WP )
				)
			);
		}

		// Run activation hook.
		do_action( 'crateship_activate' );
	}

	/**
	 * Plugin deactivation.
	 *
	 * @return void
	 */
	public function deactivate() {
		// Run deactivation hook.
		do_action( 'crateship_deactivate' );
	}

	/**
	 * Get plugin version.
	 *
	 * @return string
	 */
	public function get_version() {
		return $this->version;
	}

	/**
	 * Get bootstrap instance.
	 *
	 * @return Bootstrap
	 */
	public function get_bootstrap() {
		return $this->bootstrap;
	}

	/**
	 * Get container instance.
	 *
	 * @return Container
	 */
	public function get_container() {
		if ( null === $this->bootstrap ) {
			return null;
		}
		return $this->bootstrap->get_container();
	}

	/**
	 * Check if plugin is initialized.
	 *
	 * @return bool
	 */
	public function is_initialized() {
		return $this->initialized;
	}

	/**
	 * Get plugin path.
	 *
	 * @return string
	 */
	public function get_path() {
		return CRATESHIP_PLUGIN_DIR;
	}

	/**
	 * Get plugin URL.
	 *
	 * @return string
	 */
	public function get_url() {
		return CRATESHIP_PLUGIN_URL;
	}

	/**
	 * Get plugin basename.
	 *
	 * @return string
	 */
	public function get_basename() {
		return CRATESHIP_PLUGIN_BASENAME;
	}
}
