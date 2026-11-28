<?php
/**
 * Bootstrap
 *
 * Plugin initialization and WordPress hook registration.
 *
 * @package Crateship\Core
 */

namespace Crateship\Core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bootstrap Class
 */
class Bootstrap {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Container instance.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Service providers.
	 *
	 * @var ServiceProvider[]
	 */
	private $providers = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Initialize the plugin.
	 *
	 * @return void
	 */
	public function init() {
		$this->load_textdomain();
		$this->register_hooks();
		$this->register_service_providers();
		$this->boot_service_providers();
	}

	/**
	 * Load plugin text domain.
	 *
	 * @return void
	 */
	private function load_textdomain() {
		load_plugin_textdomain(
			CRATESHIP_TEXT_DOMAIN,
			false,
			dirname( CRATESHIP_PLUGIN_BASENAME ) . '/languages'
		);
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	private function register_hooks() {
		// Register plugin hooks from config/hooks.php.
		if ( function_exists( 'crateship_register_hooks' ) ) {
			crateship_register_hooks();
		}

		// Register admin menu hook.
		add_action( 'crateship_register_admin_menu', array( $this, 'register_admin_menu' ) );
	}

	/**
	 * Register service providers.
	 *
	 * @return void
	 */
	private function register_service_providers() {
		// Core service providers will be registered here in Phase 2.
		// For now, we register the admin menu directly.
		$admin_menu = new \Crateship\Admin\AdminMenu( $this->plugin );
		$admin_menu->register();
		$admin_menu->boot();
	}

	/**
	 * Boot service providers.
	 *
	 * @return void
	 */
	private function boot_service_providers() {
		// Service provider boot logic will be added in Phase 2.
	}

	/**
	 * Register admin menu.
	 *
	 * @return void
	 */
	public function register_admin_menu() {
		// This will be handled by AdminMenu class.
		do_action( 'crateship_admin_menu_register' );
	}

	/**
	 * Get the plugin instance.
	 *
	 * @return Plugin
	 */
	public function get_plugin() {
		return $this->plugin;
	}

	/**
	 * Get the container instance.
	 *
	 * @return Container
	 */
	public function get_container() {
		if ( null === $this->container ) {
			$this->container = new Container();
		}
		return $this->container;
	}
}
