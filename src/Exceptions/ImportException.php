<?php
/**
 * ImportException
 *
 * Import-specific exceptions.
 *
 * @package Crateship\Exceptions
 */

namespace Crateship\Exceptions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ImportException Class
 */
class ImportException extends MigrationException {

	/**
	 * Error code mapping.
	 *
	 * @var array
	 */
	private static $error_codes = array(
		3000 => 'General import error',
		3001 => 'Import file not found',
		3002 => 'Import file invalid',
		3003 => 'Import validation failed',
		3004 => 'Import interrupted',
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
}
