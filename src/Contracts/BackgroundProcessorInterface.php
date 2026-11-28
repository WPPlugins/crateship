<?php
/**
 * BackgroundProcessorInterface
 *
 * Defines contract for background processing.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BackgroundProcessorInterface
 */
interface BackgroundProcessorInterface {

	/**
	 * Dispatch a background job.
	 *
	 * @param array $data Job data.
	 * @return int Job ID.
	 */
	public function dispatch( $data );

	/**
	 * Process a background job.
	 *
	 * @param int $job_id Job ID.
	 * @return bool
	 */
	public function process( $job_id );

	/**
	 * Complete a background job.
	 *
	 * @param int $job_id Job ID.
	 * @return void
	 */
	public function complete( $job_id );
}
