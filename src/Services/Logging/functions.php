<?php
/**
 * Logging Functions
 *
 * Backward-compatible wrapper functions for logging.
 *
 * @package Crateship\Services\Logging
 */

namespace Crateship\Services\Logging;

use Crateship\Services\Logging\Logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Log an error message.
 *
 * @param string $message Error message.
 * @param array  $context Additional context.
 * @return void
 */
function crateship_log_error( $message, $context = array() ) {
	try {
		Logger::error( $message, $context );
	} catch ( \Exception $e ) {
		// Never throw exceptions from logging.
		crateship_debug_log( sprintf( '[Crateship] Logging error: %s', $e->getMessage() ) );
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
	try {
		Logger::performance( $operation, $metrics );
	} catch ( \Exception $e ) {
		// Never throw exceptions from logging.
		crateship_debug_log( sprintf( '[Crateship] Logging error: %s', $e->getMessage() ) );
	}
}

/**
 * Log a warning message.
 *
 * @param string $message Warning message.
 * @param array  $context Additional context.
 * @return void
 */
function crateship_log_warning( $message, $context = array() ) {
	try {
		Logger::warning( $message, $context );
	} catch ( \Exception $e ) {
		// Never throw exceptions from logging.
		crateship_debug_log( sprintf( '[Crateship] Logging error: %s', $e->getMessage() ) );
	}
}

/**
 * Log an info message.
 *
 * @param string $message Info message.
 * @param array  $context Additional context.
 * @return void
 */
function crateship_log_info( $message, $context = array() ) {
	try {
		Logger::info( $message, $context );
	} catch ( \Exception $e ) {
		// Never throw exceptions from logging.
		crateship_debug_log( sprintf( '[Crateship] Logging error: %s', $e->getMessage() ) );
	}
}
