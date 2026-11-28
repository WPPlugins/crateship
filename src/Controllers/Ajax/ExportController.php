<?php
/**
 * ExportController
 *
 * Handles export AJAX requests.
 *
 * @package Crateship\Controllers\Ajax
 */

namespace Crateship\Controllers\Ajax;

use Crateship\Services\Export\ExportManager;
use Crateship\Services\Export\ExportLockManager;
use Crateship\Services\Progress\ProgressTracker;
use Crateship\Core\Plugin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ExportController Class
 */
class ExportController {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Export manager.
	 *
	 * @var ExportManager
	 */
	private $export_manager;

	/**
	 * Lock manager.
	 *
	 * @var ExportLockManager
	 */
	private $lock_manager;

	/**
	 * Progress tracker.
	 *
	 * @var ProgressTracker
	 */
	private $progress_tracker;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->export_manager = new ExportManager();
		$this->lock_manager = new ExportLockManager();
	}

	/**
	 * Initialize the controller.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_ajax_crateship_start_export', array( $this, 'handle_start_export' ) );
		add_action( 'wp_ajax_crateship_get_export_progress', array( $this, 'handle_get_export_progress' ) );
		add_action( 'wp_ajax_crateship_cancel_export', array( $this, 'handle_cancel_export' ) );
		add_action( 'wp_ajax_crateship_export_health', array( $this, 'handle_export_health' ) );
	}

	/**
	 * Handle start export request.
	 *
	 * @return void
	 */
	public function handle_start_export() {

		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_export_nonce' ) ) {
			wp_send_json_error( array(
				'message' => 'Security check failed.',
				'code' => 403,
			) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array(
				'message' => 'Insufficient permissions.',
				'code' => 403,
			) );
			return;
		}

		// Get export options.
		$package_name = isset( $_POST['package_name'] ) ? sanitize_text_field( wp_unslash( $_POST['package_name'] ) ) : '';
		$include_database = isset( $_POST['include_database'] ) ? (bool) $_POST['include_database'] : true;
		$include_files = isset( $_POST['include_files'] ) ? (bool) $_POST['include_files'] : true;
		$include_uploads = isset( $_POST['include_uploads'] ) ? (bool) $_POST['include_uploads'] : true;
		$include_themes = isset( $_POST['include_themes'] ) ? (bool) $_POST['include_themes'] : true;
		$include_plugins = isset( $_POST['include_plugins'] ) ? (bool) $_POST['include_plugins'] : true;
		$include_core = isset( $_POST['include_core'] ) ? (bool) $_POST['include_core'] : true;
		

		// Build file directories based on options.
		$file_directories = array();
		$roots = crateship_content_roots();
		if ( $include_uploads ) {
			$file_directories[] = $roots['uploads'];
		}
		if ( $include_themes ) {
			$file_directories[] = $roots['themes'];
		}
		if ( $include_plugins ) {
			$file_directories[] = $roots['plugins'];
		}
		// WordPress core (wp-admin / wp-includes) is never exported: the destination
		// already has its own core, and core files cannot be addressed relative to wp-content.

		// Initialize progress tracker with auto-generated session ID.
		$this->progress_tracker = new ProgressTracker();
		$session_id = $this->progress_tracker->get_session_id();

		// Acquire lock for this session.
		if ( ! $this->lock_manager->acquire_lock( $session_id ) ) {
			wp_send_json_error( array(
				'message' => 'Export already in progress.',
				'code' => 409,
				'busy' => true,
			) );
			return;
		}

		// Initialize progress tracking.
		$this->progress_tracker->initialize( 'export', array(
			'package_name' => $package_name,
			'include_database' => $include_database,
			'include_files' => $include_files,
			'file_directories' => $file_directories,
		) );

		$this->progress_tracker->start_phase( 'export' );
		$this->progress_tracker->set_status( 'in_progress' );

		// Configure export manager.
		$config = array(
			'include_database' => $include_database,
			'include_files' => $include_files,
			'file_directories' => $file_directories,
			'chunk_size' => 10000,
			'compression_level' => 6,
			'temp_dir' => CRATESHIP_DATA_DIR . 'temp',
			'output_file' => CRATESHIP_DATA_DIR . 'backups/' . sanitize_file_name( $package_name ) . '.zip',
		);

		$this->export_manager->set_config( $config );
		$this->export_manager->set_session_id( $session_id );
		$this->export_manager->set_progress_callback( array( $this, 'handle_export_progress' ) );

		try {
			// Execute export in background (first chunk).
			$results = $this->export_manager->export( $config );

			// Save export state to progress tracker for resumption.
			if ( isset( $results['manifest_path'] ) ) {
				$this->progress_tracker->update_export_state( array(
					'manifest_path' => $results['manifest_path'],
					'current_position' => $results['current_position'],
					'total_files' => $results['total_files'],
					'current_dir_index' => $results['current_dir_index'],
					'current_phase' => $results['current_phase'],
				) );
			}

			// Save database state if present.
			if ( isset( $results['db_state'] ) ) {
				$this->progress_tracker->update_db_state( $results['db_state'] );
			}

			// Save archive state if present.
			if ( isset( $results['archive_state'] ) ) {
				$this->progress_tracker->update_archive_state( $results['archive_state'] );
			}

			// Check if export is complete.
			if ( isset( $results['is_complete'] ) && $results['is_complete'] ) {
				$this->progress_tracker->complete_phase( 'export', array(
					'archive_path' => $results['archive_path'],
					'statistics' => $results['statistics'],
				) );
				$this->progress_tracker->set_status( 'complete' );

				// Generate download URL.
				$download_url = $this->generate_download_url( $results['archive_path'] );

				wp_send_json_success( array(
					'session_id' => $session_id,
					'export_id' => $results['export_id'],
					'status' => 'completed',
					'progress' => 100,
					'download_url' => $download_url,
					'statistics' => $results['statistics'],
				) );
			} else {
				// Export in progress, return chunk results.
				$percentage = $results['total_files'] > 0 ? round( ( $results['current_position'] / $results['total_files'] ) * 100, 2 ) : 0;
				$this->progress_tracker->update_phase_progress( 'export', $percentage, array(
					'files_processed' => $results['current_position'],
					'total_files' => $results['total_files'],
				) );

				wp_send_json_success( array(
					'session_id' => $session_id,
					'status' => 'in_progress',
					'phase' => 'export',
					'files_processed' => $results['current_position'],
					'total_files' => $results['total_files'],
					'percentage' => $percentage,
					'finished' => false,
				) );
			}

		} catch ( \Exception $e ) {
			// Update progress tracker with error.
			$this->progress_tracker->fail_phase( 'export', $e->getMessage() );
			$this->progress_tracker->set_status( 'failed' );
			$this->record_export_failure( isset( $session_id ) ? $session_id : '', $e->getMessage() );

			wp_send_json_error( array(
				'message' => $e->getMessage(),
				'code' => 500,
			) );
		}
	}

	/**
	 * Handle continue export request.
	 *
	 * @return void
	 */
	public function handle_continue_export() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_export_nonce' ) ) {
			wp_send_json_error( array(
				'message' => 'Security check failed.',
				'code' => 403,
			) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array(
				'message' => 'Insufficient permissions.',
				'code' => 403,
			) );
			return;
		}

		// Get session ID.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array(
				'message' => 'Session ID not provided.',
				'code' => 400,
			) );
			return;
		}

		// Get progress from tracker using static method.
		$progress = ProgressTracker::get_session_progress( $session_id );

		if ( empty( $progress ) ) {
			wp_send_json_error( array(
				'message' => 'Session not found.',
				'code' => 404,
			) );
			return;
		}

		// Renew lock for this session before processing next chunk.
		$this->lock_manager->renew_lock( $session_id );

		// If export is still in progress, continue processing next chunk.
		crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' status=' . ( isset( $progress['status'] ) ? $progress['status'] : 'unknown' ) );

		if ( isset( $progress['status'] ) && $progress['status'] === 'in_progress' ) {
			$export_state = isset( $progress['export_state'] ) ? $progress['export_state'] : array();
			$db_state = isset( $export_state['db_state'] ) ? $export_state['db_state'] : array();
			$archive_state = isset( $export_state['archive_state'] ) ? $export_state['archive_state'] : array();

			// Use saved current_phase from ExportManager state machine.
			$current_phase = isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'scan';

			crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' dispatching phase=' . $current_phase );
			crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' export_state=' . json_encode( $export_state ) );

			switch ( $current_phase ) {
				case 'database':
					crateship_log_error( 'EXPORT CONTROLLER: calling continue_export_database' );
					$this->continue_export_database( $session_id, $export_state, $progress );
					return;
				case 'files':
					crateship_log_error( 'EXPORT CONTROLLER: calling continue_export_chunk for files phase' );
					$this->continue_export_chunk( $session_id, $export_state, $progress );
					return;
				case 'archive':
					crateship_log_error( 'EXPORT CONTROLLER: calling continue_export_archive' );
					$this->continue_export_archive( $session_id, $export_state, $progress );
					return;
				case 'complete':
					crateship_log_error( 'EXPORT CONTROLLER: calling complete_export' );
					$this->complete_export( $session_id, $progress );
					return;
				default:
					crateship_log_error( 'EXPORT CONTROLLER: unknown phase, defaulting to continue_export_chunk' );
					// Default to scan if phase not recognized.
					$this->continue_export_chunk( $session_id, $export_state, $progress );
					return;
			}
		}

		// Export is not in progress, return current status.
		$export_state = isset( $progress['export_state'] ) ? $progress['export_state'] : array();
		$percentage = 0;
		if ( isset( $export_state['total_files'] ) && $export_state['total_files'] > 0 ) {
			$percentage = round( ( $export_state['current_position'] / $export_state['total_files'] ) * 100, 2 );
		}

		wp_send_json_success( array(
			'session_id' => $session_id,
			'status' => $progress['status'],
			'phase' => isset( $progress['current_phase'] ) ? $progress['current_phase'] : '',
			'files_processed' => isset( $export_state['current_position'] ) ? $export_state['current_position'] : 0,
			'total_files' => isset( $export_state['total_files'] ) ? $export_state['total_files'] : 0,
			'percentage' => $percentage,
			'finished' => ( $progress['status'] === 'complete' ),
		) );
	}

	/**
	 * Handle get export progress request.
	 *
	 * @return void
	 */
	public function handle_get_export_progress() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_export_nonce' ) ) {
			wp_send_json_error( array(
				'message' => 'Security check failed.',
				'code' => 403,
			) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array(
				'message' => 'Insufficient permissions.',
				'code' => 403,
			) );
			return;
		}

		// Get session ID.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array(
				'message' => 'Session ID not provided.',
				'code' => 400,
			) );
			return;
		}

		// Get progress from tracker using static method.
		$progress = ProgressTracker::get_session_progress( $session_id );

		if ( empty( $progress ) ) {
			wp_send_json_error( array(
				'message' => 'Session not found.',
				'code' => 404,
			) );
			return;
		}

		// Renew lock for this session before processing next chunk.
		// The lock is session-scoped, so this only renews the current session's lock.
		// Different sessions have separate locks and don't interfere with each other.
		$this->lock_manager->renew_lock( $session_id );

		// If export is still in progress, continue processing next chunk.
		crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' status=' . ( isset( $progress['status'] ) ? $progress['status'] : 'unknown' ) );
		crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' progress[current_phase]=' . ( isset( $progress['current_phase'] ) ? $progress['current_phase'] : 'not set' ) );
		
		if ( isset( $progress['status'] ) && $progress['status'] === 'in_progress' ) {
			$export_state = isset( $progress['export_state'] ) ? $progress['export_state'] : array();
			$db_state = isset( $export_state['db_state'] ) ? $export_state['db_state'] : array();
			$archive_state = isset( $export_state['archive_state'] ) ? $export_state['archive_state'] : array();

			// Use saved current_phase from ExportManager state machine.
			$current_phase = isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'scan';

			crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' export_state[current_phase]=' . ( isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'not set' ) );
			crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' dispatching phase=' . $current_phase );
			crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' export_state=' . json_encode( $export_state ) );
			crateship_log_error( 'EXPORT CONTROLLER: Session ' . $session_id . ' db_state[is_complete]=' . ( isset( $db_state['is_complete'] ) ? ( $db_state['is_complete'] ? 'true' : 'false' ) : 'not set' ) );

			crateship_log_error( 'EXPORT CONTROLLER: ENTERING SWITCH for phase=' . $current_phase );

			switch ( $current_phase ) {
				case 'database':
					crateship_log_error( 'EXPORT CONTROLLER: CASE DATABASE matched' );
					crateship_log_error( 'EXPORT CONTROLLER: calling continue_export_database' );
					$this->continue_export_database( $session_id, $export_state, $progress );
					return;
				case 'files':
					crateship_log_error( 'EXPORT CONTROLLER: calling continue_export_chunk for files phase' );
					$this->continue_export_chunk( $session_id, $export_state, $progress );
					return;
				case 'archive':
					crateship_log_error( 'EXPORT CONTROLLER: calling continue_export_archive' );
					$this->continue_export_archive( $session_id, $export_state, $progress );
					return;
				case 'complete':
					crateship_log_error( 'EXPORT CONTROLLER: calling complete_export' );
					$this->complete_export( $session_id, $progress );
					return;
				default:
					crateship_log_error( 'EXPORT CONTROLLER: unknown phase, defaulting to continue_export_chunk' );
					// Default to scan if phase not recognized.
					$this->continue_export_chunk( $session_id, $export_state, $progress );
					return;
			}
		}

		// Return current progress.
		$export_state = isset( $progress['export_state'] ) ? $progress['export_state'] : array();
		$percentage = 0;
		if ( isset( $export_state['total_files'] ) && $export_state['total_files'] > 0 ) {
			$percentage = round( ( $export_state['current_position'] / $export_state['total_files'] ) * 100, 2 );
		}

		wp_send_json_success( array(
			'session_id' => $session_id,
			'status' => $progress['status'],
			'phase' => isset( $progress['current_phase'] ) ? $progress['current_phase'] : '',
			'files_processed' => isset( $export_state['current_position'] ) ? $export_state['current_position'] : 0,
			'total_files' => isset( $export_state['total_files'] ) ? $export_state['total_files'] : 0,
			'percentage' => $percentage,
			'finished' => ( $progress['status'] === 'complete' ),
		) );
	}

	/**
	 * Continue export with next chunk.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $export_state Export state.
	 * @param array  $progress Progress data.
	 * @return void
	 */
	private function continue_export_chunk( $session_id, $export_state, $progress ) {
		crateship_log_error( 'EXPORT CONTROLLER: continue_export_chunk() called' );
		crateship_log_error( 'EXPORT CONTROLLER: current_phase from export_state=' . ( isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'not set' ) );

		// Recreate progress tracker with session ID.
		$this->progress_tracker = new ProgressTracker( $session_id );

		// Get metadata from progress.
		$metadata = isset( $progress['metadata'] ) ? $progress['metadata'] : array();

		// Configure export manager.
		$config = array(
			'include_database' => isset( $metadata['include_database'] ) ? $metadata['include_database'] : true,
			'include_files' => isset( $metadata['include_files'] ) ? $metadata['include_files'] : true,
			'file_directories' => isset( $metadata['file_directories'] ) ? $metadata['file_directories'] : array(),
			'chunk_size' => 100,
			'compression_level' => 6,
			'temp_dir' => CRATESHIP_DATA_DIR . 'temp',
			'output_file' => CRATESHIP_DATA_DIR . 'backups/' . sanitize_file_name( isset( $metadata['package_name'] ) ? $metadata['package_name'] : 'export' ) . '.zip',
		);

		$this->export_manager->set_config( $config );
		$this->export_manager->set_session_id( $session_id );
		$this->export_manager->set_progress_callback( array( $this, 'handle_export_progress' ) );

		try {
			// Continue export with saved state.
			$options = array(
				'session_id' => $session_id,
				'manifest_path' => isset( $export_state['manifest_path'] ) ? $export_state['manifest_path'] : '',
				'current_position' => isset( $export_state['current_position'] ) ? $export_state['current_position'] : 0,
				'current_dir_index' => isset( $export_state['current_dir_index'] ) ? $export_state['current_dir_index'] : 0,
				'current_phase' => isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'scan',
				'db_state' => isset( $export_state['db_state'] ) ? $export_state['db_state'] : array(),
				'archive_state' => isset( $export_state['archive_state'] ) ? $export_state['archive_state'] : array(),
			);

			crateship_log_error( 'EXPORT CONTROLLER: calling ExportManager::export() with current_phase=' . $options['current_phase'] );

			$results = $this->export_manager->export( array_merge( $config, $options ) );

			// Update export state.
			if ( isset( $results['manifest_path'] ) ) {
				$this->progress_tracker->update_export_state( array(
					'manifest_path' => $results['manifest_path'],
					'current_position' => $results['current_position'],
					'total_files' => $results['total_files'],
					'current_dir_index' => $results['current_dir_index'],
					'current_phase' => $results['current_phase'],
				) );
			}

			// Update database state if present.
			if ( isset( $results['db_state'] ) ) {
				$this->progress_tracker->update_db_state( $results['db_state'] );
			}

			// Update archive state if present.
			if ( isset( $results['archive_state'] ) ) {
				$this->progress_tracker->update_archive_state( $results['archive_state'] );
			}

			// Check if export is complete.
			if ( isset( $results['is_complete'] ) && $results['is_complete'] ) {
				// Move to next phase based on results.
				if ( isset( $results['db_state'] ) && ! $results['db_state']['is_complete'] ) {
					// Continue database export.
					$this->continue_export_database( $session_id, $export_state, $progress );
					return;
				}
				if ( isset( $results['archive_state'] ) && empty( $results['archive_state']['is_complete'] ) ) {
					// Continue archive creation.
					$this->continue_export_archive( $session_id, $export_state, $progress );
					return;
				}
				// Export complete.
				$this->complete_export( $session_id, $progress );
				return;
			}

			// Return chunk results.
			$percentage = $results['total_files'] > 0 ? round( ( $results['current_position'] / $results['total_files'] ) * 100, 2 ) : 0;
			$this->progress_tracker->update_phase_progress( 'export', $percentage, array(
				'files_processed' => $results['current_position'],
				'total_files' => $results['total_files'],
			) );

			wp_send_json_success( array(
				'session_id' => $session_id,
				'status' => 'in_progress',
				'phase' => 'export',
				'files_processed' => $results['current_position'],
				'total_files' => $results['total_files'],
				'percentage' => $percentage,
				'finished' => false,
			) );

		} catch ( \Exception $e ) {
			$this->progress_tracker->fail_phase( 'export', $e->getMessage() );
			$this->progress_tracker->set_status( 'failed' );
			$this->record_export_failure( isset( $session_id ) ? $session_id : '', $e->getMessage() );

			wp_send_json_error( array(
				'message' => $e->getMessage(),
				'code' => 500,
			) );
		}
	}

	/**
	 * Continue export with archive phase.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $progress Progress data.
	 * @return void
	 */
	private function continue_export_archive( $session_id, $progress ) {
		crateship_log_error( '[Crateship] CONTINUE ARCHIVE START - Session: ' . $session_id );
		crateship_log_error( '[Crateship] CONTINUE ARCHIVE START - Progress parameter: ' . json_encode( $progress ) );

		// Recreate progress tracker with session ID to load fresh state from file.
		$this->progress_tracker = new ProgressTracker( $session_id );

		// Get fresh export state from ProgressTracker (not from stale $progress parameter).
		$fresh_progress = $this->progress_tracker->get_progress();
		crateship_log_error( '[Crateship] CONTINUE ARCHIVE START - Fresh progress from file: ' . json_encode( $fresh_progress ) );

		// Get metadata from fresh progress.
		$metadata = isset( $fresh_progress['metadata'] ) ? $fresh_progress['metadata'] : array();

		// Get export state from fresh progress.
		$export_state = isset( $fresh_progress['export_state'] ) ? $fresh_progress['export_state'] : array();
		$archive_state = isset( $export_state['archive_state'] ) ? $export_state['archive_state'] : array();

		crateship_log_error( '[Crateship] CONTINUE ARCHIVE START - Archive state from fresh progress: ' . json_encode( $archive_state ) );
		crateship_log_error( '[Crateship] CONTINUE ARCHIVE START - Position: ' . ( isset( $archive_state['current_position'] ) ? $archive_state['current_position'] : 'unknown' ) );
		crateship_log_error( '[Crateship] CONTINUE ARCHIVE START - Total files: ' . ( isset( $archive_state['total_files'] ) ? $archive_state['total_files'] : 'unknown' ) );

		// Configure export manager for archive phase.
		$config = array(
			'include_database' => false,
			'include_files' => false,
			'chunk_size' => 100,
			'compression_level' => 6,
			'temp_dir' => CRATESHIP_DATA_DIR . 'temp',
			'output_file' => CRATESHIP_DATA_DIR . 'backups/' . sanitize_file_name( isset( $metadata['package_name'] ) ? $metadata['package_name'] : 'export' ) . '.zip',
		);

		$this->export_manager->set_config( $config );
		$this->export_manager->set_session_id( $session_id );

		try {
			// Create archive (chunked).
			$export_dir = $config['temp_dir'] . '/' . $session_id;
			$options = array(
				'session_id' => $session_id,
				'current_phase' => isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'archive',
				'archive_state' => $archive_state,
			);
			
			crateship_log_error( '[Crateship] CONTINUE ARCHIVE - Calling ExportManager::export() with options: ' . json_encode( $options ) );
			
			$archive_results = $this->export_manager->export( array_merge( $config, $options ) );

			crateship_log_error( '[Crateship] CONTINUE ARCHIVE END - Session: ' . $session_id );
			crateship_log_error( '[Crateship] CONTINUE ARCHIVE END - Results: ' . json_encode( $archive_results ) );
			crateship_log_error( '[Crateship] CONTINUE ARCHIVE END - New position: ' . ( isset( $archive_results['current_position'] ) ? $archive_results['current_position'] : 'unknown' ) );
			crateship_log_error( '[Crateship] CONTINUE ARCHIVE END - Is complete: ' . ( isset( $archive_results['is_complete'] ) ? ( $archive_results['is_complete'] ? 'yes' : 'no' ) : 'unknown' ) );

			// Update archive state.
			if ( isset( $archive_results['archive_state'] ) ) {
				crateship_log_error( '[Crateship] Archive chunk - Updating archive state: ' . json_encode( $archive_results['archive_state'] ) );
				$this->progress_tracker->update_archive_state( $archive_results['archive_state'] );
			} else {
				crateship_log_error( '[Crateship] Archive chunk - WARNING: No archive_state in results' );
			}

			// Update export state with current_phase.
			// Ensure phase remains 'archive' so frontend polling continues to call continue_export_archive.
			crateship_log_error( '[Crateship] Archive chunk - Updating exportstate to keep phase=archive' );
			$this->progress_tracker->update_export_state( array(
				'current_phase' => 'archive', // Force phase to stay 'archive' until complete
				'current_position' => $archive_results['current_position'],
				'total_files' => $archive_results['total_files'],
			) );

			// Check if archive complete.
			if ( ! isset( $archive_results['is_complete'] ) || ! $archive_results['is_complete'] ) {
				// Return progress with overall percentage.
				// Frontend will poll again to continue the archive phase.
				$percentage = $archive_results['total_files'] > 0 ? round( ( $archive_results['current_position'] / $archive_results['total_files'] ) * 100, 2 ) : 0;
				$overall_percentage = $this->calculate_overall_progress( $export_state, array(), $archive_results['archive_state'], 'archive' );
				crateship_log_error( '[Crateship] Archive chunk - Not complete, returning progress. Position: ' . $archive_results['current_position'] . '/' . $archive_results['total_files'] );
				crateship_log_error( '[Crateship] Archive chunk - Frontend should poll again to trigger next chunk' );
				wp_send_json_success( array(
					'session_id' => $session_id,
					'status' => 'in_progress',
					'phase' => 'archive',
					'files_processed' => $archive_results['current_position'],
					'total_files' => $archive_results['total_files'],
					'percentage' => $percentage,
					'overall_percentage' => $overall_percentage,
					'finished' => false,
				) );
				return;
			}

			// Archive complete, finish export.
			$this->complete_export( $session_id, $progress, $archive_results );
			return;

		} catch ( \Exception $e ) {
			$this->progress_tracker->fail_phase( 'export', $e->getMessage() );
			$this->progress_tracker->set_status( 'failed' );
			$this->record_export_failure( isset( $session_id ) ? $session_id : '', $e->getMessage() );

			wp_send_json_error( array(
				'message' => $e->getMessage(),
				'code' => 500,
			) );
		}
	}

	/**
	 * Determine current export phase.
	 *
	 * @param array $export_state Export state.
	 * @param array $db_state Database state.
	 * @param array $archive_state Archive state.
	 * @return string Current phase.
	 */
	private function determine_export_phase( $export_state, $db_state, $archive_state ) {
		// Check if database export is incomplete.
		if ( isset( $db_state['is_started'] ) && $db_state['is_started'] && ! $db_state['is_complete'] ) {
			return 'database';
		}

		// Check if file export is incomplete.
		if ( isset( $export_state['total_files'] ) && $export_state['total_files'] > 0 ) {
			if ( ! isset( $export_state['current_position'] ) || $export_state['current_position'] < $export_state['total_files'] ) {
				return 'files';
			}
		}

		// Check if archive creation is incomplete.
		if ( isset( $archive_state['is_started'] ) && $archive_state['is_started'] && ! $archive_state['is_complete'] ) {
			return 'archive';
		}

		// All phases complete.
		return 'complete';
	}

	/**
	 * Calculate overall export progress.
	 *
	 * @param array $export_state Export state.
	 * @param array $db_state Database state.
	 * @param array $archive_state Archive state.
	 * @param string $current_phase Current phase.
	 * @return float Overall percentage (0-100).
	 */
	private function calculate_overall_progress( $export_state, $db_state, $archive_state, $current_phase ) {
		// Phase weights: Database 30%, Files 50%, Archive 20%
		$weights = array(
			'database' => 0.30,
			'files' => 0.50,
			'archive' => 0.20,
		);

		$progress = 0;

		// Database progress.
		if ( isset( $db_state['is_started'] ) && $db_state['is_started'] ) {
			$db_progress = 1.0;
			if ( ! $db_state['is_complete'] && isset( $db_state['total_rows'] ) && $db_state['total_rows'] > 0 ) {
				$db_progress = $db_state['exported_rows'] / $db_state['total_rows'];
			}
			$progress += $db_progress * $weights['database'];
		}

		// Files progress.
		if ( isset( $export_state['total_files'] ) && $export_state['total_files'] > 0 ) {
			$file_progress = 1.0;
			if ( ! isset( $export_state['current_position'] ) || $export_state['current_position'] < $export_state['total_files'] ) {
				$file_progress = $export_state['current_position'] / $export_state['total_files'];
			}
			$progress += $file_progress * $weights['files'];
		}

		// Archive progress.
		if ( isset( $archive_state['is_started'] ) && $archive_state['is_started'] ) {
			$archive_progress = 1.0;
			if ( ! $archive_state['is_complete'] && isset( $archive_state['total_files'] ) && $archive_state['total_files'] > 0 ) {
				$archive_progress = $archive_state['current_position'] / $archive_state['total_files'];
			}
			$progress += $archive_progress * $weights['archive'];
		}

		return round( $progress * 100, 2 );
	}

	/**
	 * Continue database export.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $export_state Export state.
	 * @param array  $progress Progress data.
	 * @return void
	 */
	private function continue_export_database( $session_id, $export_state, $progress ) {
		// Recreate progress tracker with session ID.
		$this->progress_tracker = new ProgressTracker( $session_id );

		// Get metadata from progress.
		$metadata = isset( $progress['metadata'] ) ? $progress['metadata'] : array();

		// Configure export manager for database phase.
		// IMPORTANT: include_files must be true to allow files phase to execute after database.
		$config = array(
			'include_database' => true,
			'include_files' => isset( $metadata['include_files'] ) ? $metadata['include_files'] : true,
			'file_directories' => isset( $metadata['file_directories'] ) ? $metadata['file_directories'] : array(),
			'chunk_size' => 10000,
			'temp_dir' => CRATESHIP_DATA_DIR . 'temp',
		);

		$this->export_manager->set_config( $config );
		$this->export_manager->set_session_id( $session_id );

		try {
			$options = array(
				'session_id' => $session_id,
				'current_phase' => isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'database',
				'db_state' => isset( $export_state['db_state'] ) ? $export_state['db_state'] : array(),
			);

			crateship_debug_log( '[CONTROLLER DB] About to call export_manager->export() with phase=' . $options['current_phase'] );
			$results = $this->export_manager->export( array_merge( $config, $options ) );
			crateship_debug_log( '[CONTROLLER DB] export_manager->export() returned' );

			crateship_log_error( 'EXPORT CONTROLLER: Database export results - is_complete=' . ( isset( $results['is_complete'] ) ? ( $results['is_complete'] ? 'true' : 'false' ) : 'not set' ) );
			crateship_log_error( 'EXPORT CONTROLLER: Database export results - exported_rows=' . ( isset( $results['exported_rows'] ) ? $results['exported_rows'] : 'not set' ) );
			crateship_log_error( 'EXPORT CONTROLLER: Database export results - total_rows=' . ( isset( $results['total_rows'] ) ? $results['total_rows'] : 'not set' ) );

			// Update database state.
			if ( isset( $results['db_state'] ) ) {
				$this->progress_tracker->update_db_state( $results['db_state'] );
			}

			// Update export state with current_phase.
			if ( isset( $results['current_phase'] ) ) {
				$this->progress_tracker->update_export_state( array(
					'current_phase' => $results['current_phase'],
					'current_position' => $results['current_position'],
					'total_files' => $results['total_files'],
				) );
			}

			// Check if database complete.
			if ( ! isset( $results['is_complete'] ) || ! $results['is_complete'] ) {
				// Return progress with overall percentage.
				$percentage = $results['total_rows'] > 0 ? round( ( $results['exported_rows'] / $results['total_rows'] ) * 100, 2 ) : 0;
				$overall_percentage = $this->calculate_overall_progress( $export_state, $results['db_state'], array(), 'database' );
				wp_send_json_success( array(
					'session_id' => $session_id,
					'status' => 'in_progress',
					'phase' => 'database',
					'rows_exported' => $results['exported_rows'],
					'total_rows' => $results['total_rows'],
					'percentage' => $percentage,
					'overall_percentage' => $overall_percentage,
					'finished' => false,
				) );
				return;
			}

			// Database complete, move to next phase.
			// IMPORTANT: Refresh export_state to get the updated current_phase before calling continue_export_chunk.
			$progress = $this->progress_tracker->get_progress();
			$export_state = isset( $progress['export_state'] ) ? $progress['export_state'] : array();

			crateship_log_error( 'EXPORT CONTROLLER: Database complete, calling continue_export_chunk' );
			crateship_log_error( 'EXPORT CONTROLLER: export_state current_phase after refresh=' . ( isset( $export_state['current_phase'] ) ? $export_state['current_phase'] : 'not set' ) );
			$this->continue_export_chunk( $session_id, $export_state, $progress );

		} catch ( \Exception $e ) {
			$this->progress_tracker->fail_phase( 'export', $e->getMessage() );
			$this->progress_tracker->set_status( 'failed' );
			$this->record_export_failure( isset( $session_id ) ? $session_id : '', $e->getMessage() );

			wp_send_json_error( array(
				'message' => $e->getMessage(),
				'code' => 500,
			) );
		}
	}

	/**
	 * Complete export and cleanup.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $progress Progress data.
	 * @param array  $archive_results Archive results.
	 * @return void
	 */
	private function complete_export( $session_id, $progress, $archive_results = null ) {
		// Recreate progress tracker with session ID.
		$this->progress_tracker = new ProgressTracker( $session_id );

		// Get archive path from results or progress.
		$archive_path = null;
		if ( $archive_results && isset( $archive_results['archive_path'] ) ) {
			$archive_path = $archive_results['archive_path'];
		} elseif ( isset( $progress['phases']['archive']['archive_path'] ) ) {
			$archive_path = $progress['phases']['archive']['archive_path'];
		}

		// Complete export phase.
		$this->progress_tracker->complete_phase( 'export', array(
			'archive_path' => $archive_path,
		) );
		$this->progress_tracker->set_status( 'complete' );

		// Release lock.
		$this->lock_manager->release_lock( $session_id );

		// Generate download URL.
		$download_url = $archive_path ? $this->generate_download_url( $archive_path ) : '';

		// Cleanup database export manager state after successful completion.
		// This deletes db_export_state.json, db_schema.json, db_data.jsonl.
		$temp_dir = CRATESHIP_DATA_DIR . 'temp';
		$db_export_manager = new \Crateship\Services\Export\DatabaseExportManager( $session_id, $temp_dir );
		$db_export_manager->cleanup();
		crateship_log_error( 'ExportController::complete_export() - Cleaned database export state for session: ' . $session_id );

		// Cleanup temp directory after successful completion.
		// This is safe because export is complete and archive is created.
		$export_dir = CRATESHIP_DATA_DIR . 'temp/' . $session_id;
		crateship_log_error( 'ExportController::complete_export() - Cleaning temp dir after successful completion: ' . $export_dir );
		$this->cleanup_temp_dir( $export_dir );

		// Record this run in the dashboard's recent activity list.
		$archive_size = $archive_path && file_exists( $archive_path ) ? filesize( $archive_path ) : 0;
		\Crateship\Services\Logging\ActivityLog::record_success(
			'export',
			sprintf(
				/* translators: %s: human-readable file size. */
				__( '%s package created', 'crateship' ),
				size_format( $archive_size )
			),
			array( 'session_id' => $session_id, 'archive_path' => $archive_path )
		);

		wp_send_json_success( array(
			'session_id' => $session_id,
			'status' => 'completed',
			'phase' => 'complete',
			'percentage' => 100,
			'finished' => true,
			'download_url' => $download_url,
		) );
	}

	/**
	 * Record an export failure in the dashboard's recent activity list.
	 *
	 * @param string $session_id Export session ID, if known.
	 * @param string $message    Error message.
	 * @return void
	 */
	private function record_export_failure( $session_id, $message ) {
		\Crateship\Services\Logging\ActivityLog::record_failure(
			'export',
			$message,
			array( 'session_id' => $session_id )
		);
	}

	/**
	 * Cleanup temporary directory.
	 *
	 * @param string $directory Directory to cleanup.
	 * @return void
	 */
	private function cleanup_temp_dir( $directory ) {
		if ( ! file_exists( $directory ) ) {
			return;
		}

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					unlink( $item->getPathname() );
				} elseif ( $item->isDir() ) {
					rmdir( $item->getPathname() );
				}
			}

			rmdir( $directory );
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error cleaning temp directory: ' . $e->getMessage() );
		}
	}

	/**
	 * Cleanup export resources.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	private function cleanup_export_resources( $session_id ) {
		// Log cleanup trigger for debugging.
		crateship_log_error( 'ExportController::cleanup_export_resources() - Session: ' . $session_id . ', Reason: User cancellation' );

		// Cleanup manifest.
		$temp_dir = CRATESHIP_DATA_DIR . 'temp';
		$manifest_manager = new \Crateship\Services\Export\ExportManifestManager( $session_id, $temp_dir );
		$manifest_manager->delete_manifest();

		// Cleanup archive manager state.
		$archive_manager = new \Crateship\Services\Export\ArchiveManager( $session_id, $temp_dir );
		$archive_manager->cleanup();

		// Cleanup database export manager state.
		$db_export_manager = new \Crateship\Services\Export\DatabaseExportManager( $session_id, $temp_dir );
		$db_export_manager->cleanup();

		// Cleanup temp directory.
		$export_dir = $temp_dir . '/' . $session_id;
		$this->cleanup_temp_dir( $export_dir );

		// Release lock.
		$this->lock_manager->release_lock( $session_id );

		crateship_log_error( 'ExportController::cleanup_export_resources() - Cleanup complete for session: ' . $session_id );
	}

	/**
	 * Handle export progress callback.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_export_progress( $event, $data, $stats ) {
		// Update progress tracker based on event.
		switch ( $event ) {
			case 'phase_start':
				$this->progress_tracker->start_phase( $data['phase'] ?? 'export', $data );
				break;
			case 'scan_complete':
				$this->progress_tracker->update_phase_progress( 'export', 20, $data );
				break;
			case 'database_complete':
				$this->progress_tracker->update_phase_progress( 'export', 60, $data );
				break;
			case 'file_copy_complete':
				$this->progress_tracker->update_phase_progress( 'export', 80, $data );
				break;
			case 'archive_complete':
				$this->progress_tracker->update_phase_progress( 'export', 95, $data );
				break;
		}
	}

	/**
	 * Handle export health check request.
	 *
	 * @return void
	 */
	public function handle_export_health() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_export_nonce' ) ) {
			wp_send_json_error( array(
				'message' => 'Security check failed.',
				'code' => 403,
			) );
			return;
		}

		// Verify capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array(
				'message' => 'Permission denied.',
				'code' => 403,
			) );
			return;
		}

		try {
			$system_check = new \Crateship\Services\System\ExportSystemCheck();
			$check_results = $system_check->run_checks();

			$health_data = array(
				'php_version' => PHP_VERSION,
				'memory_limit' => ini_get( 'memory_limit' ),
				'max_execution_time' => ini_get( 'max_execution_time' ),
				'disk_space' => $check_results['checks']['disk_space']['free_space'] ?? 0,
				'zip_support' => extension_loaded( 'zip' ),
				'system_checks' => $check_results,
			);

			// Check for active export.
			$export_status = 'idle';
			if ( ! empty( $_POST['session_id'] ) ) {
				$session_id = crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) );
				$progress_tracker = new ProgressTracker( $session_id );
				$progress = $progress_tracker->get_progress();
				if ( $progress && isset( $progress['status'] ) ) {
					$export_status = $progress['status'];
				}
			}

			$health_data['export_status'] = $export_status;

			wp_send_json_success( $health_data );

		} catch ( \Exception $e ) {
			wp_send_json_error( array(
				'message' => $e->getMessage(),
				'code' => 500,
			) );
		}
	}

	/**
	 * Handle cancel export request.
	 *
	 * @return void
	 */
	public function handle_cancel_export() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_export_nonce' ) ) {
			wp_send_json_error( array(
				'message' => 'Security check failed.',
				'code' => 403,
			) );
			return;
		}

		// Verify capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array(
				'message' => 'Permission denied.',
				'code' => 403,
			) );
			return;
		}

		// Get session ID.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array(
				'message' => 'Session ID required.',
				'code' => 400,
			) );
			return;
		}

		try {
			// Acquire lock to prevent concurrent modifications.
			if ( ! $this->lock_manager->acquire_lock( $session_id ) ) {
				wp_send_json_error( array(
					'message' => 'Export is currently being processed by another request.',
					'code' => 409,
					'busy' => true,
				) );
				return;
			}

			// Recreate progress tracker with session ID.
			$this->progress_tracker = new ProgressTracker( $session_id );

			// Mark export as cancelled.
			$this->progress_tracker->set_status( 'cancelled' );
			$this->progress_tracker->fail_phase( 'export', 'Export cancelled by user.' );

			// Cleanup export resources.
			$this->cleanup_export_resources( $session_id );

			wp_send_json_success( array(
				'session_id' => $session_id,
				'status' => 'cancelled',
				'message' => 'Export cancelled successfully.',
			) );

		} catch ( \Exception $e ) {
			// Release lock on error.
			$this->lock_manager->release_lock( $session_id );

			wp_send_json_error( array(
				'message' => $e->getMessage(),
				'code' => 500,
			) );
		}
	}

	/**
	 * Generate download URL.
	 *
	 * @param string $archive_path Archive path.
	 * @return string Download URL.
	 */
	private function generate_download_url( $archive_path ) {
		$nonce = wp_create_nonce( 'crateship_download' );
		$relative_path = str_replace( CRATESHIP_DATA_DIR, '', $archive_path );
		$relative_path = ltrim( $relative_path, '/\\' );

		return add_query_arg( array(
			'action' => 'crateship_download',
			'file' => $relative_path,
			'nonce' => $nonce,
		), admin_url( 'admin-ajax.php' ) );
	}

	/**
	 * Get export manager.
	 *
	 * @return ExportManager
	 */
	public function get_export_manager() {
		return $this->export_manager;
	}

	/**
	 * Get progress tracker.
	 *
	 * @return ProgressTracker
	 */
	public function get_progress_tracker() {
		return $this->progress_tracker;
	}

	/**
	 * Get plugin instance.
	 *
	 * @return Plugin
	 */
	public function get_plugin() {
		return $this->plugin;
	}
}
