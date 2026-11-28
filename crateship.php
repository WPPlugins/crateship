<?php
/**
 * Plugin Name: Crateship
 * Description: Move or back up a WordPress site: export the database, plugins, themes and uploads to one package and import it on another site, with table-prefix and URL rewriting.
 * Version: 1.0.0
 * Author: Nirmal Singh
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: crateship
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants (version, paths, capability, chunk sizes, etc.).
require_once __DIR__ . '/config/constants.php';

// PSR-4 autoloader (no Composer needed at runtime).
spl_autoload_register(
	static function ( $class ) {
		$map = array(
			'Crateship\\'        => CRATESHIP_PLUGIN_DIR . 'src/',
			'Psr\\Container\\' => CRATESHIP_PLUGIN_DIR . 'lib/psr-container/src/',
		);
		foreach ( $map as $prefix => $dir ) {
			$len = strlen( $prefix );
			if ( 0 === strncmp( $prefix, $class, $len ) ) {
				$file = $dir . str_replace( '\\', '/', substr( $class, $len ) ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
				return;
			}
		}
	}
);

// Load default option values.
require_once CRATESHIP_PLUGIN_DIR . 'config/defaults.php';

// Load helper functions (before hooks which may use them).
require_once CRATESHIP_PLUGIN_DIR . 'includes/functions.php';

// Load namespaced logging functions (used as an optional richer backend by
// the global crateship_log_*() wrapper functions in includes/functions.php).
if ( file_exists( CRATESHIP_PLUGIN_DIR . 'src/Services/Logging/functions.php' ) ) {
	require_once CRATESHIP_PLUGIN_DIR . 'src/Services/Logging/functions.php';
}

// Load hook registrations.
require_once CRATESHIP_PLUGIN_DIR . 'config/hooks.php';

/**
 * Get the main plugin instance.
 *
 * @return \Crateship\Core\Plugin
 */
function crateship() {
	static $plugin = null;

	if ( null === $plugin ) {
		$plugin = new \Crateship\Core\Plugin();
		$plugin->init();
	}

	return $plugin;
}

/**
 * Activation hook.
 */
function crateship_activate() {
	crateship_ensure_data_dir();
	crateship()->activate();
}

/**
 * Deactivation hook.
 */
function crateship_deactivate() {
	crateship()->deactivate();
}

// Make sure the data directory exists (also recreated if someone deletes it).
add_action( 'init', 'crateship_ensure_data_dir', 1 );

// Register activation and deactivation hooks.
register_activation_hook( __FILE__, 'crateship_activate' );
register_deactivation_hook( __FILE__, 'crateship_deactivate' );

// Initialize the plugin.
add_action( 'plugins_loaded', 'crateship' );
