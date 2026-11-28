<?php
/**
 * ExportLockManager
 *
 * Manages session locking to prevent concurrent export requests.
 *
 * @package Crateship\Services\Export
 */

namespace Crateship\Services\Export;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ExportLockManager Class
 */
class ExportLockManager {

	/**
	 * Lock timeout in seconds.
	 *
	 * @var int
	 */
	private $lock_timeout = 300; // 5 minutes.

	/**
	 * Constructor.
	 *
	 * @param int $timeout Lock timeout in seconds.
	 */
	public function __construct( $timeout = 300 ) {
		$this->lock_timeout = $timeout;
	}

	/**
	 * Acquire lock for session.
	 *
	 * @param string $session_id Session ID.
	 * @return bool True if lock acquired.
	 */
	public function acquire_lock( $session_id ) {
		$lock_key = 'crateship_lock_' . $session_id;
		$lock_value = time();

		// Check if lock exists and is not expired.
		$existing_lock = get_transient( $lock_key );

		if ( $existing_lock !== false ) {
			// Lock exists, check if expired.
			if ( ( time() - $existing_lock ) < $this->lock_timeout ) {
				// Lock is still valid.
				return false;
			}
			// Lock expired, can acquire.
		}

		// Acquire lock.
		set_transient( $lock_key, $lock_value, $this->lock_timeout );

		return true;
	}

	/**
	 * Release lock for session.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	public function release_lock( $session_id ) {
		$lock_key = 'crateship_lock_' . $session_id;
		delete_transient( $lock_key );
	}

	/**
	 * Check if session is locked.
	 *
	 * @param string $session_id Session ID.
	 * @return bool True if locked.
	 */
	public function is_locked( $session_id ) {
		$lock_key = 'crateship_lock_' . $session_id;
		$existing_lock = get_transient( $lock_key );

		if ( $existing_lock === false ) {
			return false;
		}

		// Check if expired.
		if ( ( time() - $existing_lock ) >= $this->lock_timeout ) {
			// Lock expired, release it.
			$this->release_lock( $session_id );
			return false;
		}

		return true;
	}

	/**
	 * Renew lock for session.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	public function renew_lock( $session_id ) {
		$lock_key = 'crateship_lock_' . $session_id;
		$lock_value = time();
		set_transient( $lock_key, $lock_value, $this->lock_timeout );
	}

	/**
	 * Get lock info.
	 *
	 * @param string $session_id Session ID.
	 * @return array Lock info.
	 */
	public function get_lock_info( $session_id ) {
		$lock_key = 'crateship_lock_' . $session_id;
		$existing_lock = get_transient( $lock_key );

		if ( $existing_lock === false ) {
			return array(
				'locked' => false,
				'acquired_at' => null,
				'expires_at' => null,
			);
		}

		return array(
			'locked' => true,
			'acquired_at' => $existing_lock,
			'expires_at' => $existing_lock + $this->lock_timeout,
		);
	}

	/**
	 * Set lock timeout.
	 *
	 * @param int $timeout Timeout in seconds.
	 * @return void
	 */
	public function set_lock_timeout( $timeout ) {
		$this->lock_timeout = max( 60, min( 3600, (int) $timeout ) );
	}
}
