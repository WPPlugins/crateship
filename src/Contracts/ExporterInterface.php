<?php
/**
 * ExporterInterface
 *
 * Defines contract for data exporters.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ExporterInterface
 */
interface ExporterInterface {

	/**
	 * Export data.
	 *
	 * @return bool
	 */
	public function export();

	/**
	 * Validate the export.
	 *
	 * @return bool
	 */
	public function validate();

	/**
	 * Get estimated export size.
	 *
	 * @return int
	 */
	public function getEstimatedSize();
}
