<?php
/**
 * ProgressController
 *
 * Exposes progress tracking through AJAX endpoints.
 *
 * @package Crateship\Controllers\Ajax
 */

namespace Crateship\Controllers\Ajax;

use Crateship\Core\Plugin;
use Crateship\Services\Progress\ProgressTracker;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ProgressController Class
 */
class ProgressController {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Initialize the controller.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_ajax_crateship_get_progress', array( $this, 'handle_get_progress' ) );
		add_action( 'wp_ajax_crateship_start_progress', array( $this, 'handle_start_progress' ) );
		add_action( 'wp_ajax_crateship_update_progress', array( $this, 'handle_update_progress' ) );
		add_action( 'wp_ajax_crateship_complete_progress', array( $this, 'handle_complete_progress' ) );
		add_action( 'wp_ajax_crateship_cancel_progress', array( $this, 'handle_cancel_progress' ) );
	}

	/**
	 * Handle get progress request.
	 *
	 * @return void
	 */
	public function handle_get_progress() {
		// Verify nonce.
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'crateship' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get session ID.
		$session_id = isset( $_GET['session_id'] ) ? sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Get progress.
		$progress = ProgressTracker::get_session_progress( $session_id );

		if ( empty( $progress ) ) {
			wp_send_json_error( array( 'message' => 'Progress session not found.' ) );
			return;
		}

		wp_send_json_success( array(
			'progress' => $progress,
		) );
	}

	/**
	 * Handle start progress request.
	 *
	 * @return void
	 */
	public function handle_start_progress() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get parameters.
		$operation = isset( $_POST['operation'] ) ? sanitize_text_field( wp_unslash( $_POST['operation'] ) ) : '';
		$metadata = isset( $_POST['metadata'] ) ? json_decode( sanitize_textarea_field( wp_unslash( $_POST['metadata'] ) ), true ) : array();
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $operation ) ) {
			wp_send_json_error( array( 'message' => 'Operation type not provided.' ) );
			return;
		}

		// Create tracker.
		$tracker = new ProgressTracker( $session_id );
		$tracker->initialize( $operation, $metadata );

		wp_send_json_success( array(
			'session_id' => $tracker->get_session_id(),
			'progress' => $tracker->get_progress(),
		) );
	}

	/**
	 * Handle update progress request.
	 *
	 * @return void
	 */
	public function handle_update_progress() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get parameters.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$phase = isset( $_POST['phase'] ) ? sanitize_text_field( wp_unslash( $_POST['phase'] ) ) : '';
		$progress = isset( $_POST['progress'] ) ? intval( $_POST['progress'] ) : 0;
		$data = isset( $_POST['data'] ) ? json_decode( sanitize_textarea_field( wp_unslash( $_POST['data'] ) ), true ) : array();

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Update progress.
		$tracker = new ProgressTracker( $session_id );

		if ( ! empty( $phase ) ) {
			$tracker->update_phase_progress( $phase, $progress, $data );
		} else {
			// Update overall progress directly.
			$tracker->update_metadata( array( 'progress' => $progress ) );
		}

		wp_send_json_success( array(
			'progress' => $tracker->get_progress(),
		) );
	}

	/**
	 * Handle complete progress request.
	 *
	 * @return void
	 */
	public function handle_complete_progress() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get parameters.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$phase = isset( $_POST['phase'] ) ? sanitize_text_field( wp_unslash( $_POST['phase'] ) ) : '';
		$results = isset( $_POST['results'] ) ? json_decode( sanitize_textarea_field( wp_unslash( $_POST['results'] ) ), true ) : array();

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Complete progress.
		$tracker = new ProgressTracker( $session_id );

		if ( ! empty( $phase ) ) {
			$tracker->complete_phase( $phase, $results );
		} else {
			$tracker->set_status( 'complete' );
		}

		wp_send_json_success( array(
			'progress' => $tracker->get_progress(),
		) );
	}

	/**
	 * Handle cancel progress request.
	 *
	 * @return void
	 */
	public function handle_cancel_progress() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get session ID.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Cancel progress.
		$tracker = new ProgressTracker( $session_id );
		$tracker->set_status( 'cancelled' );
		$tracker->clear();

		wp_send_json_success( array(
			'message' => 'Progress cancelled.',
		) );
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
