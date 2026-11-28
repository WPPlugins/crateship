<?php
/**
 * Plugin Constants
 *
 * This file defines all plugin-specific constants.
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin version.
if ( ! defined( 'CRATESHIP_VERSION' ) ) {
	define( 'CRATESHIP_VERSION', '1.0.0' );
}

// Plugin paths.
if ( ! defined( 'CRATESHIP_PLUGIN_FILE' ) ) {
	// dirname( __DIR__ ) rather than __DIR__ . '/../...' — the latter
	// leaves a literal, un-resolved '/config/../' segment in the string.
	// Functions like is_dir()/file_exists() tolerate that fine (the OS
	// resolves '..' transparently), but wp_mkdir_p()'s own recursive
	// directory-creation logic does not, and silently fails on it.
	define( 'CRATESHIP_PLUGIN_FILE', dirname( __DIR__ ) . '/crateship.php' );
}

if ( ! defined( 'CRATESHIP_PLUGIN_DIR' ) ) {
	define( 'CRATESHIP_PLUGIN_DIR', plugin_dir_path( CRATESHIP_PLUGIN_FILE ) );
}

if ( ! defined( 'CRATESHIP_PLUGIN_URL' ) ) {
	define( 'CRATESHIP_PLUGIN_URL', plugin_dir_url( CRATESHIP_PLUGIN_FILE ) );
}

if ( ! defined( 'CRATESHIP_PLUGIN_BASENAME' ) ) {
	define( 'CRATESHIP_PLUGIN_BASENAME', plugin_basename( CRATESHIP_PLUGIN_FILE ) );
}

// Writable data directory (temp files, backups, logs). It lives OUTSIDE the
// plugin folder so plugin updates never delete backups. The folder name
// carries a site-specific suffix so it is not guessable. It sits in the
// uploads folder under "crateship" and is excluded from every export.
if ( ! defined( 'CRATESHIP_DATA_DIR' ) ) {
	$crateship_suffix = substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ABSPATH . ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) ), 0, 12 );
	$crateship_uploads = wp_upload_dir( null, false );
	if ( ! empty( $crateship_uploads['basedir'] ) ) {
		$crateship_base = trailingslashit( $crateship_uploads['basedir'] ) . 'crateship/' . $crateship_suffix . '/';
	} else {
		// Uploads folder unavailable: fall back to the system temp folder.
		$crateship_base = trailingslashit( get_temp_dir() ) . 'crateship-' . $crateship_suffix . '/';
	}
	define( 'CRATESHIP_DATA_DIR', $crateship_base );
	unset( $crateship_suffix, $crateship_uploads, $crateship_base );
}

// Source directory.
if ( ! defined( 'CRATESHIP_SRC_DIR' ) ) {
	define( 'CRATESHIP_SRC_DIR', CRATESHIP_PLUGIN_DIR . 'src/' );
}

// Config directory.
if ( ! defined( 'CRATESHIP_CONFIG_DIR' ) ) {
	define( 'CRATESHIP_CONFIG_DIR', CRATESHIP_PLUGIN_DIR . 'config/' );
}

// Includes directory.
if ( ! defined( 'CRATESHIP_INCLUDES_DIR' ) ) {
	define( 'CRATESHIP_INCLUDES_DIR', CRATESHIP_PLUGIN_DIR . 'includes/' );
}

// Assets directory.
if ( ! defined( 'CRATESHIP_ASSETS_DIR' ) ) {
	define( 'CRATESHIP_ASSETS_DIR', CRATESHIP_PLUGIN_DIR . 'assets/' );
}

if ( ! defined( 'CRATESHIP_ASSETS_URL' ) ) {
	define( 'CRATESHIP_ASSETS_URL', CRATESHIP_PLUGIN_URL . 'assets/' );
}

// Views directory.
if ( ! defined( 'CRATESHIP_VIEWS_DIR' ) ) {
	define( 'CRATESHIP_VIEWS_DIR', CRATESHIP_PLUGIN_DIR . 'src/Views/' );
}

// Languages directory.
if ( ! defined( 'CRATESHIP_LANGUAGES_DIR' ) ) {
	define( 'CRATESHIP_LANGUAGES_DIR', CRATESHIP_PLUGIN_DIR . 'languages/' );
}

// Database table names (without prefix).
if ( ! defined( 'CRATESHIP_DB_MIGRATIONS' ) ) {
	define( 'CRATESHIP_DB_MIGRATIONS', 'crateship_migrations' );
}

if ( ! defined( 'CRATESHIP_DB_LOGS' ) ) {
	define( 'CRATESHIP_DB_LOGS', 'crateship_logs' );
}

if ( ! defined( 'CRATESHIP_DB_PROGRESS' ) ) {
	define( 'CRATESHIP_DB_PROGRESS', 'crateship_progress' );
}

// Capability required to manage migrations.
if ( ! defined( 'CRATESHIP_CAPABILITY' ) ) {
	define( 'CRATESHIP_CAPABILITY', 'manage_options' );
}

// Minimum PHP version.
if ( ! defined( 'CRATESHIP_MIN_PHP' ) ) {
	define( 'CRATESHIP_MIN_PHP', '7.4' );
}

// Minimum WordPress version.
if ( ! defined( 'CRATESHIP_MIN_WP' ) ) {
	define( 'CRATESHIP_MIN_WP', '5.0' );
}

// Memory limit for processing (in bytes).
if ( ! defined( 'CRATESHIP_MEMORY_LIMIT' ) ) {
	define( 'CRATESHIP_MEMORY_LIMIT', 268435456 ); // 256MB
}

// Maximum execution time for processing (in seconds).
if ( ! defined( 'CRATESHIP_MAX_EXECUTION_TIME' ) ) {
	define( 'CRATESHIP_MAX_EXECUTION_TIME', 300 ); // 5 minutes
}

// Chunk size for batch processing.
if ( ! defined( 'CRATESHIP_CHUNK_SIZE' ) ) {
	define( 'CRATESHIP_CHUNK_SIZE', 100 );
}

// Plugin text domain.
if ( ! defined( 'CRATESHIP_TEXT_DOMAIN' ) ) {
	define( 'CRATESHIP_TEXT_DOMAIN', 'crateship' );
}
