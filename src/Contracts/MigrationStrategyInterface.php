<?php
/**
 * MigrationStrategyInterface
 *
 * Defines contract for migration strategies.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MigrationStrategyInterface
 */
interface MigrationStrategyInterface {

	/**
	 * Execute the migration strategy.
	 *
	 * @return bool
	 */
	public function execute();

	/**
	 * Validate the migration strategy.
	 *
	 * @return bool
	 */
	public function validate();

	/**
	 * Rollback the migration strategy.
	 *
	 * @return bool
	 */
	public function rollback();

	/**
	 * Get the migration progress.
	 *
	 * @return array
	 */
	public function getProgress();
}
