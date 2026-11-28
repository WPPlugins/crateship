<?php
/**
 * RecoveryManagerInterface
 *
 * Defines contract for error recovery.
 *
 * @package Crateship\Contracts
 */

namespace Crateship\Contracts;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RecoveryManagerInterface
 */
interface RecoveryManagerInterface {

	/**
	 * Create backup.
	 *
	 * @return bool
	 */
	public function backup();

	/**
	 * Restore from backup.
	 *
	 * @return bool
	 */
	public function restore();

	/**
	 * Rollback migration.
	 *
	 * @return bool
	 */
	public function rollback();
}
