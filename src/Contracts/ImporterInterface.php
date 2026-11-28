<?php
/**
 * ImporterInterface
 *
 * Defines contract for data importers.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ImporterInterface
 */
interface ImporterInterface {

	/**
	 * Import data.
	 *
	 * @return bool
	 */
	public function import();

	/**
	 * Validate the import.
	 *
	 * @return bool
	 */
	public function validate();

	/**
	 * Prepare for import.
	 *
	 * @return bool
	 */
	public function prepare();
}
