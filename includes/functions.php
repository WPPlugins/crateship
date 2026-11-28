<?php
/**
 * Helper Functions
 *
 * Global helper functions for the plugin.
 *
 * @package Crateship
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load logging functions.
$logging_functions = CRATESHIP_PLUGIN_DIR . 'src/Services/Logging/functions.php';
if ( file_exists( $logging_functions ) ) {
	require_once $logging_functions;
}

/**
 * Check if plugin is active.
 *
 * @return bool
 */
function crateship_is_active() {
	return defined( 'CRATESHIP_VERSION' );
}

/**
 * Get plugin version.
 *
 * @return string
 */
function crateship_get_version() {
	return defined( 'CRATESHIP_VERSION' ) ? CRATESHIP_VERSION : '0.0.0';
}

/**
 * Get plugin path.
 *
 * @return string
 */
function crateship_get_path() {
	return defined( 'CRATESHIP_PLUGIN_DIR' ) ? CRATESHIP_PLUGIN_DIR : '';
}

/**
 * Get plugin URL.
 *
 * @return string
 */
function crateship_get_url() {
	return defined( 'CRATESHIP_PLUGIN_URL' ) ? CRATESHIP_PLUGIN_URL : '';
}

/**
 * Get assets URL.
 *
 * @param string $path Relative path to asset.
 * @return string
 */
function crateship_get_asset_url( $path = '' ) {
	$base_url = defined( 'CRATESHIP_ASSETS_URL' ) ? CRATESHIP_ASSETS_URL : '';
	return $base_url . ltrim( $path, '/' );
}

/**
 * Check if current user can manage migrations.
 *
 * @return bool
 */
function crateship_current_user_can() {
	return current_user_can( CRATESHIP_CAPABILITY );
}

/**
 * Sanitize migration option.
 *
 * @param mixed $value Option value.
 * @return mixed
 */
function crateship_sanitize_option( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'crateship_sanitize_option', $value );
	}

	if ( is_string( $value ) ) {
		return sanitize_text_field( $value );
	}

	if ( is_bool( $value ) ) {
		return (bool) $value;
	}

	if ( is_numeric( $value ) ) {
		return intval( $value );
	}

	return $value;
}

/**
 * Get migration capability.
 *
 * @return string
 */
function crateship_get_capability() {
	return defined( 'CRATESHIP_CAPABILITY' ) ? CRATESHIP_CAPABILITY : 'manage_options';
}

/**
 * Format file size for display.
 *
 * @param int $bytes Size in bytes.
 * @return string
 */
function crateship_format_size( $bytes ) {
	$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );

	$bytes = max( $bytes, 0 );
	$pow = floor( ( $bytes ? log( $bytes ) : 0 ) / log( 1024 ) );
	$pow = min( $pow, count( $units ) - 1 );

	$bytes /= pow( 1024, $pow );

	return sprintf( '%.2f %s', $bytes, $units[ $pow ] );
}

/**
 * Format time duration for display.
 *
 * @param int $seconds Duration in seconds.
 * @return string
 */
function crateship_format_duration( $seconds ) {
	if ( $seconds < 60 ) {
		return sprintf( '%d sec', $seconds );
	}

	if ( $seconds < 3600 ) {
		$minutes = floor( $seconds / 60 );
		return sprintf( '%d min', $minutes );
	}

	$hours = floor( $seconds / 3600 );
	$minutes = floor( ( $seconds % 3600 ) / 60 );

	if ( $minutes > 0 ) {
		return sprintf( '%d hr %d min', $hours, $minutes );
	}

	return sprintf( '%d hr', $hours );
}

/**
 * Generate a unique ID.
 *
 * @return string
 */
function crateship_generate_uuid() {
	return sprintf(
		'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0x0fff ) | 0x4000,
		wp_rand( 0, 0x3fff ) | 0x8000,
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff )
	);
}

/**
 * Check if system meets requirements.
 *
 * @return array
 */
function crateship_check_requirements() {
	$requirements = array(
		'php_version' => array(
			'required' => CRATESHIP_MIN_PHP,
			'current'  => PHP_VERSION,
			'passed'   => version_compare( PHP_VERSION, CRATESHIP_MIN_PHP, '>=' ),
		),
		'wp_version' => array(
			'required' => CRATESHIP_MIN_WP,
			'current'  => get_bloginfo( 'version' ),
			'passed'   => version_compare( get_bloginfo( 'version' ), CRATESHIP_MIN_WP, '>=' ),
		),
	);

	return $requirements;
}

/**
 * Get admin page URL.
 *
 * @param string $page Page slug.
 * @return string
 */
function crateship_get_admin_url( $page = '' ) {
	$base = 'admin.php?page=crateship';

	if ( ! empty( $page ) ) {
		$base .= '-' . $page;
	}

	return admin_url( $base );
}

/**
 * Log a debug message.
 *
 * @param string $message Message to log.
 * @return void
 */
function crateship_log_debug( $message ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		crateship_debug_log( '[Crateship] ' . $message );
	}
}

/**
 * Log an error message.
 *
 * @param string $message Message to log.
 * @param array  $context Additional context.
 * @return void
 */
function crateship_log_error( $message, $context = array() ) {
	// Use new logging system if available.
	if ( function_exists( 'Crateship\Services\Logging\crateship_log_error' ) ) {
		\Crateship\Services\Logging\crateship_log_error( $message, $context );
	} else {
		crateship_debug_log( '[Crateship ERROR] ' . $message );
	}
}

/**
 * Log a warning message.
 *
 * @param string $message Message to log.
 * @param array  $context Additional context.
 * @return void
 */
function crateship_log_warning( $message, $context = array() ) {
	// Use new logging system if available.
	if ( function_exists( 'Crateship\Services\Logging\crateship_log_warning' ) ) {
		\Crateship\Services\Logging\crateship_log_warning( $message, $context );
	} else {
		crateship_debug_log( '[Crateship WARNING] ' . $message );
	}
}

/**
 * Log an info message.
 *
 * @param string $message Message to log.
 * @param array  $context Additional context.
 * @return void
 */
function crateship_log_info( $message, $context = array() ) {
	// Use new logging system if available.
	if ( function_exists( 'Crateship\Services\Logging\crateship_log_info' ) ) {
		\Crateship\Services\Logging\crateship_log_info( $message, $context );
	} else {
		crateship_debug_log( '[Crateship INFO] ' . $message );
	}
}

/**
 * Log performance metrics.
 *
 * @param string $operation Operation name.
 * @param array  $metrics Performance metrics.
 * @return void
 */
function crateship_log_performance( $operation, $metrics = array() ) {
	// Use new logging system if available.
	if ( function_exists( 'Crateship\Services\Logging\crateship_log_performance' ) ) {
		\Crateship\Services\Logging\crateship_log_performance( $operation, $metrics );
	} else {
		crateship_debug_log( '[Crateship PERFORMANCE] ' . $operation );
	}
}

/**
 * Get the plugin data directory (temp files, backups, logs), with trailing slash.
 *
 * @return string
 */
function crateship_get_data_dir() {
	return CRATESHIP_DATA_DIR;
}

/**
 * Create the data directory tree and its web-access protection files.
 *
 * Safe to call repeatedly; does nothing when everything already exists.
 *
 * @return bool True when the directory exists and is writable.
 */
function crateship_ensure_data_dir() {
	$base = untrailingslashit( CRATESHIP_DATA_DIR );

	foreach ( array( '', '/temp', '/backups', '/logs' ) as $sub ) {
		if ( ! is_dir( $base . $sub ) ) {
			wp_mkdir_p( $base . $sub );
		}
	}

	$guards = array(
		'.htaccess'  => "# Deny direct web access.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
		'index.php'  => "<?php\n// Silence is golden.\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
	);
	foreach ( array( '/..', '', '/backups', '/temp', '/logs' ) as $sub ) {
		foreach ( $guards as $file => $content ) {
			$path = $base . $sub . '/' . $file;
			if ( is_dir( $base . $sub ) && ! file_exists( $path ) ) {
				@file_put_contents( $path, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	return is_dir( $base ) && is_writable( $base );
}

/**
 * Write a debug message, only when WordPress debug logging is on.
 *
 * @param string $message Message.
 * @return void
 */
function crateship_debug_log( $message ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
		\error_log( is_string( $message ) ? $message : wp_json_encode( $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * Is the Crateship Pro add-on active with a valid licence?
 *
 * The free plugin contains no locked features; the Pro add-on (a separate
 * plugin) hooks into this filter and adds its own features.
 *
 * @return bool
 */
function crateship_is_pro() {
	return (bool) apply_filters( 'crateship_is_pro', false );
}

/**
 * Get the directories that make up a migration package.
 *
 * Keys are the top-level folder names used inside a package. The values are the
 * real locations on this site, so custom uploads, plugins and theme paths work.
 *
 * @return array<string,string> Package folder => absolute directory (no trailing slash).
 */
function crateship_content_roots() {
	$uploads = wp_upload_dir( null, false );
	$roots   = array();

	// If WordPress cannot report an uploads folder, leave it out instead of guessing.
	if ( ! empty( $uploads['basedir'] ) ) {
		$roots['uploads'] = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
	}
	$roots['themes']  = untrailingslashit( wp_normalize_path( get_theme_root() ) );
	$roots['plugins'] = untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

	return $roots;
}

/**
 * Convert an absolute path to a package-relative path (for example "uploads/2026/a.png").
 *
 * @param string $absolute Absolute file path.
 * @return string Relative path, or an empty string when the file is outside the package roots.
 */
function crateship_package_relative_path( $absolute ) {
	$absolute = wp_normalize_path( $absolute );
	foreach ( crateship_content_roots() as $top => $root ) {
		$root = trailingslashit( $root );
		if ( 0 === strpos( $absolute, $root ) ) {
			return $top . '/' . substr( $absolute, strlen( $root ) );
		}
	}
	return '';
}

/**
 * Reduce a client-supplied id (session or upload id) to safe filename characters.
 *
 * Removes dots, slashes and anything else that could be used to walk out of a folder.
 *
 * @param string $id Raw id.
 * @return string
 */
function crateship_clean_id( $id ) {
	return substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id ), 0, 80 );
}
