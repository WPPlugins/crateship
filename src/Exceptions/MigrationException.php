<?php
/**
 * MigrationException
 *
 * Base migration exception.
 *
 * @package Crateship\Exceptions
 */

namespace Crateship\Exceptions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MigrationException Class
 */
class MigrationException extends \Exception {

	/**
	 * Error code mapping.
	 *
	 * @var array
	 */
	private static $error_codes = array(
		1000 => 'General migration error',
		1001 => 'Migration not found',
		1002 => 'Migration already in progress',
		1003 => 'Migration failed',
		1004 => 'Invalid migration state',
	);

	/**
	 * Constructor.
	 *
	 * @param string     $message Error message.
	 * @param int        $code Error code.
	 * @param \Throwable $previous Previous exception.
	 */
	public function __construct( $message = '', $code = 0, $previous = null ) {
		if ( empty( $message ) && isset( self::$error_codes[ $code ] ) ) {
			$message = self::$error_codes[ $code ];
		}

		parent::__construct( $message, $code, $previous );
	}

	/**
	 * Get error message for code.
	 *
	 * @param int $code Error code.
	 * @return string
	 */
	public static function get_message_for_code( $code ) {
		return isset( self::$error_codes[ $code ] ) ? self::$error_codes[ $code ] : 'Unknown error';
	}
}
