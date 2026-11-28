<?php
/**
 * ExportException
 *
 * Export-specific exceptions.
 *
 * @package Crateship\Exceptions
 */

namespace Crateship\Exceptions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ExportException Class
 */
class ExportException extends MigrationException {

	/**
	 * Error code mapping.
	 *
	 * @var array
	 */
	private static $error_codes = array(
		2000 => 'General export error',
		2001 => 'Export directory not writable',
		2002 => 'Export file creation failed',
		2003 => 'Export validation failed',
		2004 => 'Export interrupted',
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
