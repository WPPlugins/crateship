<?php
/**
 * Logger
 *
 * Provides logging utilities for Crateship.
 *
 * @package Crateship\Services\Logging
 */

namespace Crateship\Services\Logging;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logger Class
 */
class Logger {

	/**
	 * Log prefix.
	 *
	 * @var string
	 */
	private static $prefix = '[Crateship]';

	/**
	 * Log an error message.
	 *
	 * @param string $message Error message.
	 * @param array  $context Additional context.
	 * @return void
	 */
	public static function error( $message, $context = array() ) {
		self::log( 'ERROR', $message, $context );
	}

	/**
	 * Log a performance metric.
	 *
	 * @param string $operation Operation name.
	 * @param array  $metrics Performance metrics.
	 * @return void
	 */
	public static function performance( $operation, $metrics = array() ) {
		$message = sprintf( 'Performance: %s', $operation );
		self::log( 'PERFORMANCE', $message, $metrics );
	}

	/**
	 * Log a warning message.
	 *
	 * @param string $message Warning message.
	 * @param array  $context Additional context.
	 * @return void
	 */
	public static function warning( $message, $context = array() ) {
		self::log( 'WARNING', $message, $context );
	}

	/**
	 * Log an info message.
	 *
	 * @param string $message Info message.
	 * @param array  $context Additional context.
	 * @return void
	 */
	public static function info( $message, $context = array() ) {
		self::log( 'INFO', $message, $context );
	}

	/**
	 * Internal logging method.
	 *
	 * @param string $level Log level.
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 * @return void
	 */
	private static function log( $level, $message, $context = array() ) {
		$timestamp = gmdate( 'Y-m-d H:i:s' );
		$log_line = sprintf( '%s[%s][%s]', self::$prefix, $level, $timestamp );
		
		// Add session_id if available.
		if ( isset( $context['session_id'] ) ) {
			$log_line .= sprintf( '[session %s]', $context['session_id'] );
		}
		
		$log_line .= ' ' . $message;
		
		// Add context if provided.
		if ( ! empty( $context ) ) {
			// Remove session_id from context to avoid duplication.
			unset( $context['session_id'] );
			
			if ( ! empty( $context ) ) {
				$log_line .= ' ' . wp_json_encode( $context );
			}
		}
		
		// Log to WordPress error log.
		crateship_debug_log( $log_line );
	}
}
