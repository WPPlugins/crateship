<?php
/**
 * ValidatorInterface
 *
 * Defines contract for validation.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ValidatorInterface
 */
interface ValidatorInterface {

	/**
	 * Validate data.
	 *
	 * @param mixed $data Data to validate.
	 * @return bool
	 */
	public function validate( $data );

	/**
	 * Get validation errors.
	 *
	 * @return array
	 */
	public function getErrors();

	/**
	 * Get validation warnings.
	 *
	 * @return array
	 */
	public function getWarnings();
}
