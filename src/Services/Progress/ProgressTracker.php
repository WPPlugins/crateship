<?php
/**
 * ProgressTracker
 *
 * Tracks progress for upload, extraction, and restore operations.
 *
 * @package Crateship\Services\Progress
 */

namespace Crateship\Services\Progress;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ProgressTracker Class
 */
class ProgressTracker {

	/**
	 * Progress storage key prefix.
	 *
	 * @var string
	 */
	private $storage_prefix = 'crateship_progress_';

	/**
	 * Current session ID.
	 *
	 * @var string
	 */
	private $session_id;

	/**
	 * Progress data.
	 *
	 * @var array
	 */
	private $progress = array();

	/**
	 * Constructor.
	 *
	 * @param string $session_id Session ID.
	 */
	public function __construct( $session_id = '' ) {
		if ( empty( $session_id ) ) {
			$this->session_id = crateship_generate_uuid();
		} else {
			$this->session_id = $session_id;
		}

		$this->load_progress();
	}

	/**
	 * Initialize progress tracking.
	 *
	 * @param string $operation Operation type (upload, extraction, restore).
	 * @param array  $metadata Operation metadata.
	 * @return void
	 */
	public function initialize( $operation, $metadata = array() ) {
		$this->progress = array(
			'session_id' => $this->session_id,
			'operation' => $operation,
			'status' => 'initialized',
			'progress' => 0,
			'start_time' => microtime( true ),
			'end_time' => null,
			'elapsed_time' => 0,
			'estimated_time_remaining' => null,
			'metadata' => $metadata,
			'phases' => array(),
			'current_phase' => null,
			'errors' => array(),
			'warnings' => array(),
			// Export-specific data for chunked processing.
			'export_state' => array(
				'manifest_path' => '',
				'current_position' => 0,
				'total_files' => 0,
				'current_dir_index' => 0,
				'archive_state' => array(
					'is_started' => false,
					'is_complete' => false,
					'current_position' => 0,
					'total_files' => 0,
				),
				'db_state' => array(
					'is_started' => false,
					'is_complete' => false,
					'current_table_index' => 0,
					'exported_rows' => 0,
					'total_rows' => 0,
				),
			),
		);

		$this->save_progress();
	}

	/**
	 * Start a phase.
	 *
	 * @param string $phase Phase name.
	 * @param array  $metadata Phase metadata.
	 * @return void
	 */
	public function start_phase( $phase, $metadata = array() ) {
		$this->progress['current_phase'] = $phase;
		$this->progress['phases'][ $phase ] = array(
			'status' => 'in_progress',
			'start_time' => microtime( true ),
			'end_time' => null,
			'progress' => 0,
			'metadata' => $metadata,
		);

		$this->save_progress();
	}

	/**
	 * Update phase progress.
	 *
	 * @param string $phase Phase name.
	 * @param int    $progress Progress percentage (0-100).
	 * @param array  $data Additional data.
	 * @return void
	 */
	public function update_phase_progress( $phase, $progress, $data = array() ) {
		if ( ! isset( $this->progress['phases'][ $phase ] ) ) {
			$this->start_phase( $phase );
		}

		$this->progress['phases'][ $phase ]['progress'] = min( 100, max( 0, $progress ) );
		$this->progress['phases'][ $phase ]['metadata'] = array_merge(
			$this->progress['phases'][ $phase ]['metadata'],
			$data
		);

		// Update overall progress.
		$this->update_overall_progress();

		$this->save_progress();
	}

	/**
	 * Complete a phase.
	 *
	 * @param string $phase Phase name.
	 * @param array  $results Phase results.
	 * @return void
	 */
	public function complete_phase( $phase, $results = array() ) {
		if ( isset( $this->progress['phases'][ $phase ] ) ) {
			$this->progress['phases'][ $phase ]['status'] = 'complete';
			$this->progress['phases'][ $phase ]['end_time'] = microtime( true );
			$this->progress['phases'][ $phase ]['progress'] = 100;
			$this->progress['phases'][ $phase ]['results'] = $results;
		}

		$this->update_overall_progress();
		$this->save_progress();
	}

	/**
	 * Fail a phase.
	 *
	 * @param string $phase Phase name.
	 * @param string $error Error message.
	 * @return void
	 */
	public function fail_phase( $phase, $error ) {
		if ( isset( $this->progress['phases'][ $phase ] ) ) {
			$this->progress['phases'][ $phase ]['status'] = 'failed';
			$this->progress['phases'][ $phase ]['end_time'] = microtime( true );
			$this->progress['phases'][ $phase ]['error'] = $error;
		}

		$this->progress['status'] = 'failed';
		$this->progress['end_time'] = microtime( true );
		$this->add_error( $error );

		$this->save_progress();
	}

	/**
	 * Update overall progress.
	 *
	 * @return void
	 */
	private function update_overall_progress() {
		if ( empty( $this->progress['phases'] ) ) {
			return;
		}

		$total_progress = 0;
		$phase_count = count( $this->progress['phases'] );

		foreach ( $this->progress['phases'] as $phase ) {
			$total_progress += $phase['progress'];
		}

		$this->progress['progress'] = round( $total_progress / $phase_count, 2 );

		// Update elapsed time.
		$this->progress['elapsed_time'] = round( microtime( true ) - $this->progress['start_time'], 3 );

		// Estimate remaining time.
		if ( $this->progress['progress'] > 0 ) {
			$rate = $this->progress['progress'] / $this->progress['elapsed_time'];
			$remaining_progress = 100 - $this->progress['progress'];
			$this->progress['estimated_time_remaining'] = round( $remaining_progress / $rate, 3 );
		}
	}

	/**
	 * Set operation status.
	 *
	 * @param string $status Status (initialized, in_progress, complete, failed, cancelled).
	 * @return void
	 */
	public function set_status( $status ) {
		$this->progress['status'] = $status;

		if ( $status === 'complete' || $status === 'failed' || $status === 'cancelled' ) {
			$this->progress['end_time'] = microtime( true );
			$this->progress['elapsed_time'] = round( $this->progress['end_time'] - $this->progress['start_time'], 3 );
		}

		$this->save_progress();
	}

	/**
	 * Add error.
	 *
	 * @param string $error Error message.
	 * @return void
	 */
	public function add_error( $error ) {
		$this->progress['errors'][] = array(
			'message' => $error,
			'time' => microtime( true ),
		);

		$this->save_progress();
	}

	/**
	 * Add warning.
	 *
	 * @param string $warning Warning message.
	 * @return void
	 */
	public function add_warning( $warning ) {
		$this->progress['warnings'][] = array(
			'message' => $warning,
			'time' => microtime( true ),
		);

		$this->save_progress();
	}

	/**
	 * Update metadata.
	 *
	 * @param array $metadata Metadata to update.
	 * @return void
	 */
	public function update_metadata( $metadata ) {
		$this->progress['metadata'] = array_merge( $this->progress['metadata'], $metadata );
		$this->save_progress();
	}

	/**
	 * Update export state.
	 *
	 * @param array $state Export state data.
	 * @return void
	 */
	public function update_export_state( $state ) {
		if ( ! isset( $this->progress['export_state'] ) ) {
			$this->progress['export_state'] = array(
				'manifest_path' => '',
				'current_position' => 0,
				'total_files' => 0,
				'current_dir_index' => 0,
				'archive_state' => array(
					'is_started' => false,
					'is_complete' => false,
					'current_position' => 0,
					'total_files' => 0,
				),
				'db_state' => array(
					'is_started' => false,
					'is_complete' => false,
					'current_table_index' => 0,
					'exported_rows' => 0,
					'total_rows' => 0,
				),
			);
		}

		$this->progress['export_state'] = array_merge( $this->progress['export_state'], $state );
		$this->save_progress();
	}

	/**
	 * Get export state.
	 *
	 * @return array Export state.
	 */
	public function get_export_state() {
		return isset( $this->progress['export_state'] ) ? $this->progress['export_state'] : array(
			'manifest_path' => '',
			'current_position' => 0,
			'total_files' => 0,
			'current_dir_index' => 0,
			'archive_state' => array(
				'is_started' => false,
				'is_complete' => false,
				'current_position' => 0,
				'total_files' => 0,
			),
			'db_state' => array(
				'is_started' => false,
				'is_complete' => false,
				'current_table_index' => 0,
				'exported_rows' => 0,
				'total_rows' => 0,
			),
		);
	}

	/**
	 * Save progress to storage.
	 *
	 * @return void
	 */
	private function save_progress() {
		$key = $this->storage_prefix . $this->session_id;
		set_transient( $key, $this->progress, HOUR_IN_SECONDS );
	}

	/**
	 * Load progress from storage.
	 *
	 * @return void
	 */
	private function load_progress() {
		$key = $this->storage_prefix . $this->session_id;
		$stored = get_transient( $key );

		if ( $stored !== false && is_array( $stored ) ) {
			$this->progress = $stored;
		}
	}

	/**
	 * Get progress data.
	 *
	 * @return array Progress data.
	 */
	public function get_progress() {
		// Refresh from storage.
		$this->load_progress();

		return $this->progress;
	}

	/**
	 * Get session ID.
	 *
	 * @return string Session ID.
	 */
	public function get_session_id() {
		return $this->session_id;
	}

	/**
	 * Get operation status.
	 *
	 * @return string Status.
	 */
	public function get_status() {
		$this->load_progress();
		return isset( $this->progress['status'] ) ? $this->progress['status'] : 'unknown';
	}

	/**
	 * Get progress percentage.
	 *
	 * @return float Progress percentage.
	 */
	public function get_progress_percentage() {
		$this->load_progress();
		return isset( $this->progress['progress'] ) ? $this->progress['progress'] : 0;
	}

	/**
	 * Clear progress data.
	 *
	 * @return void
	 */
	public function clear() {
		$key = $this->storage_prefix . $this->session_id;
		delete_transient( $key );
		$this->progress = array();
	}

	/**
	 * Get progress for session.
	 *
	 * @param string $session_id Session ID.
	 * @return array Progress data.
	 */
	public static function get_session_progress( $session_id ) {
		$key = 'crateship_progress_' . $session_id;
		$progress = get_transient( $key );

		return $progress !== false ? $progress : array();
	}

	/**
	 * Delete session progress.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	public static function delete_session_progress( $session_id ) {
		$key = 'crateship_progress_' . $session_id;
		delete_transient( $key );
	}

	/**
	 * Clean up old progress sessions.
	 *
	 * @param int $max_age Maximum age in seconds.
	 * @return int Number of sessions cleaned up.
	 */
	public static function cleanup_old_sessions( $max_age = HOUR_IN_SECONDS ) {
		global $wpdb;

		// This is a simplified cleanup. In production, you might want to use
		// a more sophisticated approach to track and clean up transients.
		// WordPress transients are automatically cleaned up on access,
		// but this ensures old sessions are removed.

		// For now, return 0 as WordPress handles transient cleanup.
		return 0;
	}

	/**
	 * Check if export is complete.
	 *
	 * @return bool True if complete.
	 */
	public function is_export_complete() {
		$state = $this->get_export_state();
		return isset( $state['current_position'] ) && isset( $state['total_files'] ) &&
			$state['current_position'] >= $state['total_files'];
	}

	/**
	 * Update archive state.
	 *
	 * @param array $state Archive state data.
	 * @return void
	 */
	public function update_archive_state( $state ) {
		crateship_log_error( 'ProgressTracker::update_archive_state() - Received state: ' . json_encode( $state ) );

		$existing_state = isset( $this->progress['export_state']['archive_state'] ) ? $this->progress['export_state']['archive_state'] : 'not set';
		crateship_log_error( 'ProgressTracker::update_archive_state() - Existing archive_state: ' . json_encode( $existing_state ) );

		if ( ! isset( $this->progress['export_state']['archive_state'] ) ) {
			$this->progress['export_state']['archive_state'] = array(
				'is_started' => false,
				'is_complete' => false,
				'current_position' => 0,
				'total_files' => 0,
			);
		}

		$this->progress['export_state']['archive_state'] = array_merge(
			$this->progress['export_state']['archive_state'],
			$state
		);

		crateship_log_error( 'ProgressTracker::update_archive_state() - Merged state: ' . json_encode( $this->progress['export_state']['archive_state'] ) );
		$this->save_progress();
	}

	/**
	 * Get archive state.
	 *
	 * @return array Archive state.
	 */
	public function get_archive_state() {
		$export_state = $this->get_export_state();
		return isset( $export_state['archive_state'] ) ? $export_state['archive_state'] : array(
			'is_started' => false,
			'is_complete' => false,
			'current_position' => 0,
			'total_files' => 0,
		);
	}

	/**
	 * Update database state.
	 *
	 * @param array $state Database state data.
	 * @return void
	 */
	public function update_db_state( $state ) {
		if ( ! isset( $this->progress['export_state']['db_state'] ) ) {
			$this->progress['export_state']['db_state'] = array(
				'is_started' => false,
				'is_complete' => false,
				'current_table_index' => 0,
				'exported_rows' => 0,
				'total_rows' => 0,
			);
		}

		$this->progress['export_state']['db_state'] = array_merge(
			$this->progress['export_state']['db_state'],
			$state
		);
		$this->save_progress();
	}

	/**
	 * Get database state.
	 *
	 * @return array Database state.
	 */
	public function get_db_state() {
		$export_state = $this->get_export_state();
		return isset( $export_state['db_state'] ) ? $export_state['db_state'] : array(
			'is_started' => false,
			'is_complete' => false,
			'current_table_index' => 0,
			'exported_rows' => 0,
			'total_rows' => 0,
		);
	}
}
