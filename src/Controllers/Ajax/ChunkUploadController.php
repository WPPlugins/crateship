<?php
/**
 * ChunkUploadController
 *
 * Handles chunked file uploads with sequence validation and checksum verification.
 *
 * @package Crateship\Controllers\Ajax
 */

namespace Crateship\Controllers\Ajax;

use Crateship\Core\Plugin;
use Crateship\Exceptions\StorageException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ChunkUploadController Class
 */
class ChunkUploadController {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Temp directory.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * Chunk metadata storage.
	 *
	 * @var array
	 */
	private $chunk_sessions = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->temp_dir = CRATESHIP_DATA_DIR . 'temp/chunks';
	}

	/**
	 * Initialize the controller.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_ajax_crateship_chunk_upload', array( $this, 'handle_chunk_upload' ) );
		add_action( 'wp_ajax_crateship_chunk_init', array( $this, 'handle_chunk_init' ) );
		add_action( 'wp_ajax_crateship_chunk_complete', array( $this, 'handle_chunk_complete' ) );
		add_action( 'wp_ajax_crateship_chunk_verify', array( $this, 'handle_chunk_verify' ) );
		add_action( 'wp_ajax_crateship_chunk_resume', array( $this, 'handle_chunk_resume' ) );
	}

	/**
	 * Handle chunk initialization.
	 *
	 * @return void
	 */
	public function handle_chunk_init() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_chunk_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get file info.
		$file_name = isset( $_POST['file_name'] ) ? sanitize_file_name( wp_unslash( $_POST['file_name'] ) ) : '';
		$file_size = isset( $_POST['file_size'] ) ? intval( $_POST['file_size'] ) : 0;
		$total_chunks = isset( $_POST['total_chunks'] ) ? intval( $_POST['total_chunks'] ) : 1;
		$chunk_size = isset( $_POST['chunk_size'] ) ? intval( $_POST['chunk_size'] ) : 0;
		$file_hash = isset( $_POST['file_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['file_hash'] ) ) : '';

		if ( empty( $file_name ) || $file_size === 0 ) {
			wp_send_json_error( array( 'message' => 'Invalid file information.' ) );
			return;
		}

		// Generate unique session ID.
		$session_id = crateship_generate_uuid();

		// Create session directory.
		$session_dir = $this->temp_dir . '/' . $session_id;
		if ( ! wp_mkdir_p( $session_dir ) ) {
			wp_send_json_error( array( 'message' => 'Failed to create session directory.' ) );
			return;
		}

		// Initialize chunk session.
		$this->chunk_sessions[ $session_id ] = array(
			'file_name' => $file_name,
			'file_size' => $file_size,
			'total_chunks' => $total_chunks,
			'chunk_size' => $chunk_size,
			'file_hash' => $file_hash,
			'received_chunks' => array(),
			'chunk_hashes' => array(),
			'status' => 'initialized',
			'created_at' => time(),
			'updated_at' => time(),
		);

		// Save session metadata.
		$this->save_session_metadata( $session_id );

		wp_send_json_success( array(
			'session_id' => $session_id,
			'chunk_size' => $chunk_size,
			'total_chunks' => $total_chunks,
		) );
	}

	/**
	 * Handle chunk upload.
	 *
	 * @return void
	 */
	public function handle_chunk_upload() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_chunk_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get chunk parameters.
		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$chunk_index = isset( $_POST['chunk_index'] ) ? intval( $_POST['chunk_index'] ) : 0;
		$chunk_hash = isset( $_POST['chunk_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['chunk_hash'] ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Load session metadata.
		$session = $this->load_session_metadata( $session_id );
		if ( ! $session ) {
			wp_send_json_error( array( 'message' => 'Session not found or expired.' ) );
			return;
		}

		// Check if file was uploaded.
		if ( ! isset( $_FILES['chunk']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['chunk']['error'] ) {
			wp_send_json_error( array( 'message' => 'Chunk upload failed.' ) );
			return;
		}

		$chunk = array(
			'size'     => isset( $_FILES['chunk']['size'] ) ? absint( $_FILES['chunk']['size'] ) : 0,
			'tmp_name' => isset( $_FILES['chunk']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['chunk']['tmp_name'] ) ) : '',
		);

		if ( empty( $chunk['tmp_name'] ) || ! is_uploaded_file( $chunk['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => 'Invalid upload.' ) );
			return;
		}

		// Validate chunk size.
		if ( $chunk['size'] > $session['chunk_size'] && $chunk_index < $session['total_chunks'] - 1 ) {
			wp_send_json_error( array( 'message' => 'Chunk size exceeds expected size.' ) );
			return;
		}

		// Validate chunk sequence.
		if ( ! $this->validate_chunk_sequence( $session, $chunk_index ) ) {
			wp_send_json_error( array( 'message' => 'Invalid chunk sequence.' ) );
			return;
		}

		// Verify chunk hash if provided.
		if ( ! empty( $chunk_hash ) ) {
			$actual_hash = md5_file( $chunk['tmp_name'] );
			if ( $actual_hash !== $chunk_hash ) {
				wp_send_json_error( array( 'message' => 'Chunk checksum mismatch.' ) );
				return;
			}
		}

		// Save chunk to session directory.
		$chunk_file = $session['session_dir'] ?? $this->temp_dir . '/' . $session_id . '/chunk_' . $chunk_index;
		if ( ! copy( $chunk['tmp_name'], $chunk_file ) ) {
			wp_send_json_error( array( 'message' => 'Failed to save chunk.' ) );
			return;
		}

		// Update session metadata.
		$session['received_chunks'][] = $chunk_index;
		$session['chunk_hashes'][ $chunk_index ] = $chunk_hash;
		$session['status'] = 'uploading';
		$session['updated_at'] = time();

		// Sort received chunks.
		sort( $session['received_chunks'] );

		// Save updated metadata.
		$this->save_session_metadata( $session_id, $session );

		wp_send_json_success( array(
			'session_id' => $session_id,
			'chunk_index' => $chunk_index,
			'chunks_received' => count( $session['received_chunks'] ),
			'total_chunks' => $session['total_chunks'],
			'progress' => ( count( $session['received_chunks'] ) / $session['total_chunks'] ) * 100,
		) );
	}

	/**
	 * Handle chunk completion.
	 *
	 * @return void
	 */
	public function handle_chunk_complete() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_chunk_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Load session metadata.
		$session = $this->load_session_metadata( $session_id );
		if ( ! $session ) {
			wp_send_json_error( array( 'message' => 'Session not found.' ) );
			return;
		}

		// Validate all chunks received.
		if ( count( $session['received_chunks'] ) !== $session['total_chunks'] ) {
			wp_send_json_error( array(
				'message' => sprintf( 'Not all chunks received. Expected: %d, Received: %d',
					$session['total_chunks'],
					count( $session['received_chunks'] )
				),
			) );
			return;
		}

		// Merge chunks.
		$merged_file = $this->merge_chunks( $session_id, $session );
		if ( ! $merged_file ) {
			wp_send_json_error( array( 'message' => 'Failed to merge chunks.' ) );
			return;
		}

		// Verify file checksum if provided.
		if ( ! empty( $session['file_hash'] ) ) {
			$actual_hash = md5_file( $merged_file );
			if ( $actual_hash !== $session['file_hash'] ) {
				unlink( $merged_file );
				wp_send_json_error( array(
					'message' => sprintf( 'File checksum mismatch. Expected: %s, Actual: %s',
						$session['file_hash'],
						$actual_hash
					),
				) );
				return;
			}
		}

		// Update session metadata.
		$session['status'] = 'complete';
		$session['merged_file'] = $merged_file;
		$session['completed_at'] = time();
		$this->save_session_metadata( $session_id, $session );

		wp_send_json_success( array(
			'session_id' => $session_id,
			'file_name' => $session['file_name'],
			'file_size' => $session['file_size'],
			'file_path' => $merged_file,
			'duration' => $session['completed_at'] - $session['created_at'],
		) );
	}

	/**
	 * Handle chunk verification.
	 *
	 * @return void
	 */
	public function handle_chunk_verify() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_chunk_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Load session metadata.
		$session = $this->load_session_metadata( $session_id );
		if ( ! $session ) {
			wp_send_json_error( array( 'message' => 'Session not found.' ) );
			return;
		}

		// Verify each chunk.
		$missing_chunks = array();
		$corrupted_chunks = array();

		for ( $i = 0; $i < $session['total_chunks']; $i++ ) {
			if ( ! in_array( $i, $session['received_chunks'], true ) ) {
				$missing_chunks[] = $i;
				continue;
			}

			// Verify chunk file exists.
			$chunk_file = $this->temp_dir . '/' . $session_id . '/chunk_' . $i;
			if ( ! file_exists( $chunk_file ) ) {
				$corrupted_chunks[] = $i;
				continue;
			}

			// Verify chunk hash if available.
			if ( isset( $session['chunk_hashes'][ $i ] ) && ! empty( $session['chunk_hashes'][ $i ] ) ) {
				$actual_hash = md5_file( $chunk_file );
				if ( $actual_hash !== $session['chunk_hashes'][ $i ] ) {
					$corrupted_chunks[] = $i;
				}
			}
		}

		wp_send_json_success( array(
			'session_id' => $session_id,
			'total_chunks' => $session['total_chunks'],
			'received_chunks' => count( $session['received_chunks'] ),
			'missing_chunks' => $missing_chunks,
			'corrupted_chunks' => $corrupted_chunks,
			'is_complete' => empty( $missing_chunks ) && empty( $corrupted_chunks ),
		) );
	}

	/**
	 * Handle chunk resume.
	 *
	 * @return void
	 */
	public function handle_chunk_resume() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_chunk_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		$session_id = isset( $_POST['session_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Session ID not provided.' ) );
			return;
		}

		// Load session metadata.
		$session = $this->load_session_metadata( $session_id );
		if ( ! $session ) {
			wp_send_json_error( array( 'message' => 'Session not found or expired.' ) );
			return;
		}

		// Check if session can be resumed.
		if ( $session['status'] === 'complete' ) {
			wp_send_json_error( array( 'message' => 'Upload already complete.' ) );
			return;
		}

		// Calculate missing chunks.
		$missing_chunks = array();
		for ( $i = 0; $i < $session['total_chunks']; $i++ ) {
			if ( ! in_array( $i, $session['received_chunks'], true ) ) {
				$missing_chunks[] = $i;
			}
		}

		wp_send_json_success( array(
			'session_id' => $session_id,
			'file_name' => $session['file_name'],
			'file_size' => $session['file_size'],
			'chunk_size' => $session['chunk_size'],
			'total_chunks' => $session['total_chunks'],
			'received_chunks' => $session['received_chunks'],
			'missing_chunks' => $missing_chunks,
			'progress' => ( count( $session['received_chunks'] ) / $session['total_chunks'] ) * 100,
		) );
	}

	/**
	 * Validate chunk sequence.
	 *
	 * @param array $session Session metadata.
	 * @param int   $chunk_index Chunk index.
	 * @return bool True if valid.
	 */
	private function validate_chunk_sequence( $session, $chunk_index ) {
		// Check if chunk index is within valid range.
		if ( $chunk_index < 0 || $chunk_index >= $session['total_chunks'] ) {
			return false;
		}

		// Check if chunk was already received.
		if ( in_array( $chunk_index, $session['received_chunks'], true ) ) {
			return false;
		}

		return true;
	}

	const MERGE_CHUNKS = true;

	/**
	 * Merge chunks into final file.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $session Session metadata.
	 * @return string|false Merged file path or false on failure.
	 */
	private function merge_chunks( $session_id, $session ) {
		$session_dir = $this->temp_dir . '/' . $session_id;
		$merged_file = $session_dir . '/' . $session['file_name'];

		// Open output file.
		$output_handle = fopen( $merged_file, 'wb' );
		if ( ! $output_handle ) {
			return false;
		}

		// Merge chunks in sequence.
		for ( $i = 0; $i < $session['total_chunks']; $i++ ) {
			$chunk_file = $session_dir . '/chunk_' . $i;

			if ( ! file_exists( $chunk_file ) ) {
				fclose( $output_handle );
				return false;
			}

			// Read and write chunk.
			$chunk_handle = fopen( $chunk_file, 'rb' );
			if ( ! $chunk_handle ) {
				fclose( $output_handle );
				return false;
			}

			while ( ! feof( $chunk_handle ) ) {
				$chunk_data = fread( $chunk_handle, 8192 );
				if ( fwrite( $output_handle, $chunk_data ) === false ) {
					fclose( $chunk_handle );
					fclose( $output_handle );
					return false;
				}
			}

			fclose( $chunk_handle );
		}

		fclose( $output_handle );

		// Verify merged file size.
		$actual_size = filesize( $merged_file );
		if ( $actual_size !== $session['file_size'] ) {
			unlink( $merged_file );
			return false;
		}

		return $merged_file;
	}

	/**
	 * Save session metadata to file.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $session Session metadata.
	 * @return void
	 */
	private function save_session_metadata( $session_id, $session = null ) {
		if ( $session !== null ) {
			$this->chunk_sessions[ $session_id ] = $session;
		}

		$metadata_file = $this->temp_dir . '/' . $session_id . '/metadata.json';
		file_put_contents( $metadata_file, json_encode( $this->chunk_sessions[ $session_id ] ) );
	}

	/**
	 * Load session metadata from file.
	 *
	 * @param string $session_id Session ID.
	 * @return array|false Session metadata or false if not found.
	 */
	private function load_session_metadata( $session_id ) {
		$metadata_file = $this->temp_dir . '/' . $session_id . '/metadata.json';

		if ( ! file_exists( $metadata_file ) ) {
			return false;
		}

		$session = json_decode( file_get_contents( $metadata_file ), true );

		if ( ! is_array( $session ) ) {
			return false;
		}

		$session['session_dir'] = $this->temp_dir . '/' . $session_id;
		$this->chunk_sessions[ $session_id ] = $session;

		return $session;
	}

	/**
	 * Cleanup expired sessions.
	 *
	 * @param int $max_age Maximum age in seconds.
	 * @return int Number of sessions cleaned up.
	 */
	public function cleanup_expired_sessions( $max_age = 86400 ) {
		if ( ! file_exists( $this->temp_dir ) ) {
			return 0;
		}

		$count = 0;
		$cutoff_time = time() - $max_age;

		try {
			$iterator = new \DirectoryIterator( $this->temp_dir );

			foreach ( $iterator as $item ) {
				if ( $item->isDir() && ! $item->isDot() ) {
					$metadata_file = $item->getPathname() . '/metadata.json';

					if ( file_exists( $metadata_file ) ) {
						$session = json_decode( file_get_contents( $metadata_file ), true );
						if ( isset( $session['updated_at'] ) && $session['updated_at'] < $cutoff_time ) {
							$this->remove_session_directory( $item->getPathname() );
							$count++;
						}
					}
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error cleaning expired sessions: ' . $e->getMessage() );
		}

		return $count;
	}

	/**
	 * Remove session directory.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	private function remove_session_directory( $directory ) {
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
			crateship_log_error( 'Error removing session directory: ' . $e->getMessage() );
		}
	}

	/**
	 * Get session metadata.
	 *
	 * @param string $session_id Session ID.
	 * @return array|false Session metadata or false if not found.
	 */
	public function get_session_metadata( $session_id ) {
		return $this->load_session_metadata( $session_id );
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
