<?php
/**
 * RecoveryException
 *
 * Recovery-specific exceptions.
 *
 * @package Crateship\Exceptions
 */

namespace Crateship\Exceptions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RecoveryException Class
 */
class RecoveryException extends MigrationException {

	/**
	 * Error code mapping.
	 *
	 * @var array
	 */
	private static $error_codes = array(
		4000 => 'General recovery error',
		4001 => 'Backup creation failed',
		4002 => 'Backup not found',
		4003 => 'Restore failed',
		4004 => 'Rollback failed',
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
