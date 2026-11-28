<?php
/**
 * StorageException
 *
 * Storage-specific exceptions.
 *
 * @package Crateship\Exceptions
 */

namespace Crateship\Exceptions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * StorageException Class
 */
class StorageException extends MigrationException {

	/**
	 * Error code mapping.
	 *
	 * @var array
	 */
	private static $error_codes = array(
		5000 => 'General storage error',
		5001 => 'Storage directory not writable',
		5002 => 'File write failed',
		5003 => 'File read failed',
		5004 => 'File not found',
		5005 => 'Storage quota exceeded',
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
