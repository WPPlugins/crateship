<?php
/**
 * ValidationException
 *
 * Validation-specific exceptions.
 *
 * @package Crateship\Exceptions
 */

namespace Crateship\Exceptions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ValidationException Class
 */
class ValidationException extends MigrationException {

	/**
	 * Validation errors.
	 *
	 * @var array
	 */
	private $errors = array();

	/**
	 * Validation warnings.
	 *
	 * @var array
	 */
	private $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param string     $message Error message.
	 * @param array      $errors Validation errors.
	 * @param array      $warnings Validation warnings.
	 * @param int        $code Error code.
	 * @param \Throwable $previous Previous exception.
	 */
	public function __construct( $message = '', $errors = array(), $warnings = array(), $code = 0, $previous = null ) {
		$this->errors = $errors;
		$this->warnings = $warnings;

		parent::__construct( $message, $code, $previous );
	}

	/**
	 * Get validation errors.
	 *
	 * @return array
	 */
	public function get_errors() {
		return $this->errors;
	}

	/**
	 * Get validation warnings.
	 *
	 * @return array
	 */
	public function get_warnings() {
		return $this->warnings;
	}

	/**
	 * Add validation error.
	 *
	 * @param string $field Field name.
	 * @param string $message Error message.
	 * @return void
	 */
	public function add_error( $field, $message ) {
		$this->errors[ $field ] = $message;
	}

	/**
	 * Add validation warning.
	 *
	 * @param string $field Field name.
	 * @param string $message Warning message.
	 * @return void
	 */
	public function add_warning( $field, $message ) {
		$this->warnings[ $field ] = $message;
	}

	/**
	 * Check if has errors.
	 *
	 * @return bool
	 */
	public function has_errors() {
		return ! empty( $this->errors );
	}

	/**
	 * Check if has warnings.
	 *
	 * @return bool
	 */
	public function has_warnings() {
		return ! empty( $this->warnings );
	}
}
