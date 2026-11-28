<?php
/**
 * TransactionManager
 *
 * Manages database transactions with nested transaction support.
 *
 * @package Crateship\Services\Import
 */

namespace Crateship\Services\Import;

use Crateship\Exceptions\ImportException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TransactionManager Class
 */
class TransactionManager {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Transaction depth for nested transactions.
	 *
	 * @var int
	 */
	private $transaction_depth = 0;

	/**
	 * Savepoint names stack.
	 *
	 * @var array
	 */
	private $savepoints = array();

	/**
	 * Whether transaction is active.
	 *
	 * @var bool
	 */
	private $in_transaction = false;

	/**
	 * Whether to auto-rollback on fatal errors.
	 *
	 * @var bool
	 */
	private $auto_rollback = true;

	/**
	 * Fatal error patterns.
	 *
	 * @var array
	 */
	private $fatal_errors = array(
		'lost connection',
		'mysql server has gone away',
		'deadlock',
		'lock wait timeout',
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Begin transaction.
	 *
	 * @return bool True if successful.
	 * @throws ImportException If transaction cannot be started.
	 */
	public function begin() {
		// Check if already in transaction.
		if ( $this->in_transaction ) {
			// Use savepoint for nested transaction.
			return $this->create_savepoint();
		}

		// Start new transaction.
		$result = $this->wpdb->query( 'START TRANSACTION' );

		if ( $result === false ) {
			throw new ImportException(
				sprintf( 'Failed to start transaction: %s', $this->wpdb->last_error ),
				3005
			);
		}

		$this->in_transaction = true;
		$this->transaction_depth = 1;

		return true;
	}

	/**
	 * Commit transaction.
	 *
	 * @return bool True if successful.
	 * @throws ImportException If commit fails.
	 */
	public function commit() {
		if ( ! $this->in_transaction ) {
			return false;
		}

		// If nested transaction, release savepoint.
		if ( $this->transaction_depth > 1 ) {
			return $this->release_savepoint();
		}

		// Commit main transaction.
		$result = $this->wpdb->query( 'COMMIT' );

		if ( $result === false ) {
			$error = $this->wpdb->last_error;
			$this->rollback();
			throw new ImportException(
				sprintf( 'Failed to commit transaction: %s', $error ),
				3006
			);
		}

		$this->in_transaction = false;
		$this->transaction_depth = 0;
		$this->savepoints = array();

		return true;
	}

	/**
	 * Rollback transaction.
	 *
	 * @return bool True if successful.
	 */
	public function rollback() {
		if ( ! $this->in_transaction ) {
			return false;
		}

		// If nested transaction, rollback to savepoint.
		if ( $this->transaction_depth > 1 ) {
			return $this->rollback_to_savepoint();
		}

		// Rollback main transaction.
		$result = $this->wpdb->query( 'ROLLBACK' );

		// Reset state regardless of result.
		$this->in_transaction = false;
		$this->transaction_depth = 0;
		$this->savepoints = array();

		return $result !== false;
	}

	/**
	 * Create savepoint for nested transaction.
	 *
	 * @return bool True if successful.
	 */
	private function create_savepoint() {
		$savepoint_name = 'sp_' . $this->transaction_depth . '_' . uniqid();
		$this->savepoints[] = $savepoint_name;
		$this->transaction_depth++;

		$sql = sprintf( 'SAVEPOINT %s', $savepoint_name );
		$result = $this->wpdb->query( $sql );

		if ( $result === false ) {
			// If savepoints not supported, fall back to no nesting.
			$this->transaction_depth--;
			array_pop( $this->savepoints );
			return false;
		}

		return true;
	}

	/**
	 * Release savepoint.
	 *
	 * @return bool True if successful.
	 */
	private function release_savepoint() {
		if ( empty( $this->savepoints ) ) {
			return false;
		}

		$savepoint_name = array_pop( $this->savepoints );
		$this->transaction_depth--;

		$sql = sprintf( 'RELEASE SAVEPOINT %s', $savepoint_name );
		$result = $this->wpdb->query( $sql );

		if ( $result === false ) {
			// Some databases don't support RELEASE SAVEPOINT.
			// This is not critical, the savepoint will be released on commit.
			return true;
		}

		return true;
	}

	/**
	 * Rollback to savepoint.
	 *
	 * @return bool True if successful.
	 */
	private function rollback_to_savepoint() {
		if ( empty( $this->savepoints ) ) {
			return false;
		}

		$savepoint_name = array_pop( $this->savepoints );
		$this->transaction_depth--;

		$sql = sprintf( 'ROLLBACK TO SAVEPOINT %s', $savepoint_name );
		$result = $this->wpdb->query( $sql );

		return $result !== false;
	}

	/**
	 * Execute callback within transaction.
	 *
	 * @param callable $callback Callback to execute.
	 * @return mixed Callback result.
	 * @throws ImportException If transaction fails.
	 */
	public function transactional( $callback ) {
		$this->begin();

		try {
			$result = call_user_func( $callback );

			$this->commit();

			return $result;

		} catch ( \Exception $e ) {
			// Check if fatal error.
			if ( $this->auto_rollback && $this->is_fatal_error( $e->getMessage() ) ) {
				$this->rollback();
				throw new ImportException(
					sprintf( 'Fatal error during transaction: %s', $e->getMessage() ),
					3007,
					$e
				);
			}

			// Rollback on any exception.
			$this->rollback();

			throw $e;
		}
	}

	/**
	 * Check if error is fatal.
	 *
	 * @param string $error Error message.
	 * @return bool True if fatal.
	 */
	private function is_fatal_error( $error ) {
		$error_lower = strtolower( $error );

		foreach ( $this->fatal_errors as $pattern ) {
			if ( strpos( $error_lower, $pattern ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Set auto-rollback on fatal errors.
	 *
	 * @param bool $auto Whether to auto-rollback.
	 * @return void
	 */
	public function set_auto_rollback( $auto ) {
		$this->auto_rollback = (bool) $auto;
	}

	/**
	 * Set fatal error patterns.
	 *
	 * @param array $patterns Fatal error patterns.
	 * @return void
	 */
	public function set_fatal_errors( $patterns ) {
		$this->fatal_errors = $patterns;
	}

	/**
	 * Add fatal error pattern.
	 *
	 * @param string $pattern Error pattern.
	 * @return void
	 */
	public function add_fatal_error( $pattern ) {
		$this->fatal_errors[] = strtolower( $pattern );
	}

	/**
	 * Check if in transaction.
	 *
	 * @return bool True if in transaction.
	 */
	public function in_transaction() {
		return $this->in_transaction;
	}

	/**
	 * Get transaction depth.
	 *
	 * @return int Transaction depth.
	 */
	public function get_transaction_depth() {
		return $this->transaction_depth;
	}

	/**
	 * Get savepoints.
	 *
	 * @return array Savepoints.
	 */
	public function get_savepoints() {
		return $this->savepoints;
	}

	/**
	 * Check if savepoints are supported.
	 *
	 * @return bool True if supported.
	 */
	public function savepoints_supported() {
		// Try to create and release a test savepoint.
		$test_name = 'test_savepoint_' . uniqid();

		$result = $this->wpdb->query( sprintf( 'SAVEPOINT %s', $test_name ) );
		if ( $result === false ) {
			return false;
		}

		$this->wpdb->query( sprintf( 'RELEASE SAVEPOINT %s', $test_name ) );

		return true;
	}

	/**
	 * Get WordPress database instance.
	 *
	 * @return \wpdb
	 */
	public function get_wpdb() {
		return $this->wpdb;
	}
}
