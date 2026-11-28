<?php
/**
 * ProgressTrackerInterface
 *
 * Defines contract for progress tracking.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ProgressTrackerInterface
 */
interface ProgressTrackerInterface {

	/**
	 * Start tracking progress.
	 *
	 * @param string $operation Operation identifier.
	 * @return void
	 */
	public function start( $operation );

	/**
	 * Update progress.
	 *
	 * @param int $completed Completed items.
	 * @param int $total Total items.
	 * @return void
	 */
	public function update( $completed, $total );

	/**
	 * Complete tracking.
	 *
	 * @return void
	 */
	public function complete();

	/**
	 * Get current progress.
	 *
	 * @return array
	 */
	public function getProgress();
}
