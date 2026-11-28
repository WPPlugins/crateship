<?php
/**
 * LoggerInterface
 *
 * Defines contract for logging.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LoggerInterface
 */
interface LoggerInterface {

	/**
	 * Log a message.
	 *
	 * @param string $level Log level.
	 * @param string $message Log message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function log( $level, $message, $context = array() );

	/**
	 * Log debug message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function debug( $message, $context = array() );

	/**
	 * Log info message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function info( $message, $context = array() );

	/**
	 * Log warning message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function warning( $message, $context = array() );

	/**
	 * Log error message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function error( $message, $context = array() );
}
