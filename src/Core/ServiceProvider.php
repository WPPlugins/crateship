<?php
/**
 * ServiceProvider
 *
 * Abstract base for service providers.
 *
 * @package Crateship\Core
 */

namespace Crateship\Core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ServiceProvider Class
 */
abstract class ServiceProvider {

	/**
	 * Container instance.
	 *
	 * @var Container
	 */
	protected $container;

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	protected $plugin;

	/**
	 * Whether the provider is deferred.
	 *
	 * @var bool
	 */
	protected $defer = false;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin = null ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register services with the container.
	 *
	 * @return void
	 */
	abstract public function register();

	/**
	 * Boot the service provider.
	 *
	 * @return void
	 */
	public function boot() {
		// Override in child classes if needed.
	}

	/**
	 * Set the container instance.
	 *
	 * @param Container $container Container instance.
	 * @return void
	 */
	public function set_container( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Get the container instance.
	 *
	 * @return Container
	 */
	public function get_container() {
		return $this->container;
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
	 * Check if the provider is deferred.
	 *
	 * @return bool
	 */
	public function is_deferred() {
		return $this->defer;
	}

	/**
	 * Get the services provided by the provider.
	 *
	 * @return array
	 */
	public function provides() {
		return array();
	}
}
