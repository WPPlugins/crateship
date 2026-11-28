<?php
/**
 * UploadManager
 *
 * Handles AJAX file uploads with chunking and resume support.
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
 * UploadManager Class
 */
class UploadManager {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Allowed file extensions.
	 *
	 * @var array
	 */
	private $allowed_extensions = array( 'zip' );

	/**
	 * Maximum file size (bytes).
	 *
	 * @var int
	 */
	private $max_file_size;

	/**
	 * Chunk size threshold (2GB).
	 *
	 * @var int
	 */
	private $chunk_threshold = 2147483648; // 2GB

	/**
	 * Temp directory.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * Upload metadata storage.
	 *
	 * @var array
	 */
	private $upload_metadata = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->max_file_size = $this->get_max_upload_size();
		$this->temp_dir = CRATESHIP_DATA_DIR . 'temp/uploads';
	}

	/**
	 * Initialize the controller.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_ajax_crateship_upload_chunk', array( $this, 'handle_chunk_upload' ) );
		add_action( 'wp_ajax_crateship_upload_init', array( $this, 'handle_upload_init' ) );
		add_action( 'wp_ajax_crateship_upload_complete', array( $this, 'handle_upload_complete' ) );
		add_action( 'wp_ajax_crateship_upload_resume', array( $this, 'handle_upload_resume' ) );
	}

	/**
	 * Handle upload initialization.
	 *
	 * @return void
	 */
	public function handle_upload_init() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_upload' ) ) {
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
		
		crateship_debug_log( '[Crateship] Upload init - file_name: ' . $file_name . ', file_size: ' . $file_size . ', total_chunks (from POST): ' . $total_chunks );

		if ( empty( $file_name ) ) {
			wp_send_json_error( array( 'message' => 'File name not provided.' ) );
			return;
		}

		// Validate file extension.
		if ( ! $this->validate_extension( $file_name ) ) {
			wp_send_json_error( array( 'message' => 'Invalid file extension. Only ZIP files are allowed.' ) );
			return;
		}

		if ( $file_size <= 0 ) {
			wp_send_json_error( array( 'message' => 'File is empty or its size is unknown.' ) );
			return;
		}

		// Validate file size (only the optional hard cap; PHP limits apply per chunk, not per package).
		if ( $file_size > $this->max_file_size ) {
			wp_send_json_error( array(
				'message' => sprintf( 'File size exceeds maximum allowed size of %s.', crateship_format_size( $this->max_file_size ) ),
			) );
			return;
		}

		if ( ! $this->has_disk_space( $file_size ) ) {
			wp_send_json_error( array(
				'message' => sprintf( 'Not enough free disk space on the server to store a %s package.', crateship_format_size( $file_size ) ),
			) );
			return;
		}

		// Generate unique upload ID.
		$upload_id = $this->generate_upload_id();

		// Create upload directory.
		$upload_dir = $this->temp_dir . '/' . $upload_id;
		$mkdir_result = wp_mkdir_p( $upload_dir );
		if ( ! $mkdir_result ) {
			wp_send_json_error( array( 'message' => 'Failed to create upload directory.' ) );
			return;
		}

		// Store upload metadata.
		// The server is authoritative for chunk size / count (client values are ignored).
		$chunk_size   = $this->calculate_chunk_size( $file_size );
		$chunks_total = (int) max( 1, ceil( $file_size / $chunk_size ) );
		
		crateship_debug_log( '[Crateship] Upload init - calculated chunks_total: ' . $chunks_total );
		
		$this->upload_metadata[ $upload_id ] = array(
			'file_name' => $file_name,
			'file_size' => $file_size,
			'upload_dir' => $upload_dir,
			'chunk_size' => $chunk_size,
			'chunks_total' => $chunks_total,
			'chunks_uploaded' => 0,
			'bytes_uploaded' => 0,
			'status' => 'initialized',
			'created_at' => time(),
		);

		// Save metadata to file.
		$this->save_upload_metadata( $upload_id );

		wp_send_json_success( array(
			'upload_id' => $upload_id,
			'chunk_size' => $this->upload_metadata[ $upload_id ]['chunk_size'],
			'chunks_total' => $this->upload_metadata[ $upload_id ]['chunks_total'],
		) );
	}

	/**
	 * Handle chunk upload (large files).
	 *
	 * @return void
	 */
	public function handle_chunk_upload() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		// Get upload parameters.
		$upload_id = isset( $_POST['upload_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) ) : '';
		$chunk_index = isset( $_POST['chunk_index'] ) ? intval( $_POST['chunk_index'] ) : 0;
		$total_chunks = isset( $_POST['total_chunks'] ) ? intval( $_POST['total_chunks'] ) : 1;
		
		crateship_debug_log( '[Crateship] Chunk upload - upload_id: ' . $upload_id . ', chunk_index: ' . $chunk_index . ', total_chunks: ' . $total_chunks );

		if ( empty( $upload_id ) ) {
			wp_send_json_error( array( 'message' => 'Upload ID not provided.' ) );
			return;
		}

		// Load upload metadata.
		$metadata = $this->load_upload_metadata( $upload_id );
		if ( ! $metadata ) {
			wp_send_json_error( array( 'message' => 'Upload session not found or expired.' ) );
			return;
		}

		// Check if file was uploaded.
		if ( ! isset( $_FILES['chunk']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['chunk']['error'] ) {
			$code = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : -1;
			wp_send_json_error( array( 'message' => $this->upload_error_message( $code ) ) );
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
		if ( $chunk['size'] > $metadata['chunk_size'] ) {
			wp_send_json_error( array( 'message' => 'Chunk size exceeds expected size.' ) );
			return;
		}

		$chunk_index = max( 0, $chunk_index );
		if ( $chunk_index >= (int) $metadata['chunks_total'] ) {
			wp_send_json_error( array( 'message' => 'Chunk index out of range.' ) );
			return;
		}

		// Chunks must arrive in order; a retried (already stored) chunk is simply rewritten in place.
		if ( $chunk_index > (int) $metadata['chunks_uploaded'] ) {
			wp_send_json_error( array(
				'message'    => 'Chunk received out of order.',
				'next_chunk' => (int) $metadata['chunks_uploaded'],
			) );
			return;
		}

		// Write chunk at its absolute offset (idempotent, safe for client retries).
		$temp_file   = $metadata['upload_dir'] . '/' . $metadata['file_name'] . '.part';
		$offset      = $chunk_index * (int) $metadata['chunk_size'];
		$file_handle = fopen( $temp_file, file_exists( $temp_file ) ? 'r+b' : 'wb' );

		if ( ! $file_handle ) {
			wp_send_json_error( array( 'message' => 'Failed to open file for writing.' ) );
			return;
		}

		$in = fopen( $chunk['tmp_name'], 'rb' );
		if ( ! $in ) {
			fclose( $file_handle );
			wp_send_json_error( array( 'message' => 'Failed to read uploaded chunk.' ) );
			return;
		}

		fseek( $file_handle, $offset );
		$written = stream_copy_to_stream( $in, $file_handle );
		fclose( $in );
		fflush( $file_handle );
		fclose( $file_handle );

		if ( false === $written || (int) $written !== (int) $chunk['size'] ) {
			wp_send_json_error( array( 'message' => 'Failed to write chunk data (disk full?).' ) );
			return;
		}

		if ( $chunk_index === (int) $metadata['chunks_uploaded'] ) {
			$metadata['chunks_uploaded']++;
		}
		$metadata['bytes_uploaded'] = min( (int) $metadata['file_size'], $offset + (int) $written );
		$metadata['status']         = 'uploading';

		// Check if upload is complete.
		if ( $metadata['chunks_uploaded'] >= $metadata['chunks_total'] ) {
			clearstatcache( true, $temp_file );
			$actual = filesize( $temp_file );
			if ( (int) $actual !== (int) $metadata['file_size'] ) {
				wp_send_json_error( array(
					'message' => sprintf( 'Upload incomplete: expected %d bytes, received %d.', $metadata['file_size'], $actual ),
				) );
				return;
			}

			$final_file = $metadata['upload_dir'] . '/' . $metadata['file_name'];
			if ( ! @rename( $temp_file, $final_file ) ) {
				if ( ! @copy( $temp_file, $final_file ) ) {
					wp_send_json_error( array( 'message' => 'Failed to finalize upload.' ) );
					return;
				}
				@unlink( $temp_file );
			}

			$metadata['status']       = 'complete';
			$metadata['file_path']    = $final_file;
			$metadata['completed_at'] = time();
		}

		// Save updated metadata.
		$this->save_upload_metadata( $upload_id, $metadata );

		wp_send_json_success( array(
			'upload_id' => $upload_id,
			'chunk_index' => $chunk_index,
			'chunks_uploaded' => $metadata['chunks_uploaded'],
			'chunks_total' => $metadata['chunks_total'],
			'bytes_uploaded' => $metadata['bytes_uploaded'],
			'file_size' => $metadata['file_size'],
			'status' => $metadata['status'],
		) );
	}

	/**
	 * Handle upload completion.
	 *
	 * @return void
	 */
	public function handle_upload_complete() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		$upload_id = isset( $_POST['upload_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) ) : '';

		if ( empty( $upload_id ) ) {
			wp_send_json_error( array( 'message' => 'Upload ID not provided.' ) );
			return;
		}

		// Load upload metadata.
		$metadata = $this->load_upload_metadata( $upload_id );
		if ( ! $metadata ) {
			wp_send_json_error( array( 'message' => 'Upload session not found.' ) );
			return;
		}

		// Validate uploaded file.
		if ( $metadata['status'] !== 'complete' ) {
			wp_send_json_error( array( 'message' => 'Upload not complete.' ) );
			return;
		}

		// Validate file integrity.
		if ( ! file_exists( $metadata['file_path'] ) ) {
			wp_send_json_error( array( 'message' => 'Uploaded file not found.' ) );
			return;
		}

		$actual_size = filesize( $metadata['file_path'] );
		if ( $actual_size !== $metadata['file_size'] ) {
			wp_send_json_error( array(
				'message' => sprintf( 'File size mismatch. Expected: %s, Actual: %s', 
					crateship_format_size( $metadata['file_size'] ),
					crateship_format_size( $actual_size )
				),
			) );
			return;
		}

		wp_send_json_success( array(
			'upload_id' => $upload_id,
			'file_name' => $metadata['file_name'],
			'file_size' => $metadata['file_size'],
			'file_path' => $metadata['file_path'],
			'duration' => $metadata['completed_at'] - $metadata['created_at'],
		) );
	}

	/**
	 * Handle upload resume.
	 *
	 * @return void
	 */
	public function handle_upload_resume() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'crateship_upload' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
			return;
		}

		$upload_id = isset( $_POST['upload_id'] ) ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) ) : '';

		if ( empty( $upload_id ) ) {
			wp_send_json_error( array( 'message' => 'Upload ID not provided.' ) );
			return;
		}

		// Load upload metadata.
		$metadata = $this->load_upload_metadata( $upload_id );
		if ( ! $metadata ) {
			wp_send_json_error( array( 'message' => 'Upload session not found or expired.' ) );
			return;
		}

		// Check if upload can be resumed.
		if ( $metadata['status'] === 'complete' ) {
			wp_send_json_error( array( 'message' => 'Upload already complete.' ) );
			return;
		}

		// Calculate next chunk index.
		$next_chunk = $metadata['chunks_uploaded'];

		wp_send_json_success( array(
			'upload_id' => $upload_id,
			'file_name' => $metadata['file_name'],
			'file_size' => $metadata['file_size'],
			'chunk_size' => $metadata['chunk_size'],
			'chunks_total' => $metadata['chunks_total'],
			'chunks_uploaded' => $metadata['chunks_uploaded'],
			'next_chunk' => $next_chunk,
			'bytes_uploaded' => $metadata['bytes_uploaded'],
		) );
	}

	/**
	 * Validate file extension.
	 *
	 * @param string $file_name File name.
	 * @return bool True if valid.
	 */
	private function validate_extension( $file_name ) {
		$extension = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
		return in_array( $extension, $this->allowed_extensions, true );
	}

	/**
	 * Generate unique upload ID.
	 *
	 * @return string Upload ID.
	 */
	private function generate_upload_id() {
		return crateship_generate_uuid();
	}

	/**
	 * Calculate the per-request chunk size.
	 *
	 * The chunk size is derived from the server's real per-request limits
	 * (upload_max_filesize, post_max_size, memory_limit and WordPress'
	 * wp_max_upload_size), so a package of ANY size can be uploaded even on
	 * hosts that only allow 2MB per request. The client always uses the value
	 * returned from the server.
	 *
	 * @param int $file_size File size in bytes (unused, kept for compatibility).
	 * @return int Chunk size in bytes.
	 */
	private function calculate_chunk_size( $file_size = 0 ) {
		$limits = array();

		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $ini ) {
			$bytes = $this->parse_size( ini_get( $ini ) );
			// 0 or -1 means "no limit" in PHP ini.
			if ( $bytes > 0 && $bytes < PHP_INT_MAX ) {
				$limits[] = $bytes;
			}
		}

		if ( function_exists( 'wp_max_upload_size' ) ) {
			$wp_max = (int) wp_max_upload_size();
			if ( $wp_max > 0 ) {
				$limits[] = $wp_max;
			}
		}

		$memory = $this->parse_size( ini_get( 'memory_limit' ) );
		if ( $memory > 0 && $memory < PHP_INT_MAX ) {
			// A chunk is buffered in memory while being appended; stay well below the limit.
			$limits[] = (int) floor( $memory / 8 );
		}

		$ceiling = 8 * 1024 * 1024; // 8MB is plenty and passes through most proxies/WAFs.
		$limit   = empty( $limits ) ? $ceiling : min( $limits );

		// Leave 20% headroom for multipart overhead (boundaries, other POST fields).
		$chunk = (int) floor( $limit * 0.8 );
		$chunk = max( 64 * 1024, min( $ceiling, $chunk ) );

		/**
		 * Filter the upload chunk size in bytes.
		 *
		 * @param int $chunk Chunk size in bytes.
		 */
		$chunk = (int) apply_filters( 'crateship_chunk_size', $chunk );

		return max( 64 * 1024, $chunk );
	}

	/**
	 * Get maximum total package size.
	 *
	 * Uploads are chunked, so PHP's per-request limits do NOT limit the package
	 * size. By default only free disk space limits it (checked at init).
	 * Use the `crateship_max_package_size` filter to set a hard cap.
	 *
	 * @return int Maximum size in bytes (PHP_INT_MAX when unlimited).
	 */
	private function get_max_upload_size() {
		return (int) apply_filters( 'crateship_max_package_size', PHP_INT_MAX );
	}

	/**
	 * Check free disk space for an incoming package.
	 *
	 * @param int $file_size Package size in bytes.
	 * @return bool True when there is (or cannot be determined to be no) room.
	 */
	private function has_disk_space( $file_size ) {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return true;
		}
		$dir = is_dir( $this->temp_dir ) ? $this->temp_dir : dirname( $this->temp_dir );
		while ( $dir && ! is_dir( $dir ) && dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
		}
		$free = @disk_free_space( $dir );
		if ( false === $free ) {
			return true;
		}
		return $free > ( $file_size * 1.1 );
	}

	/**
	 * Human readable PHP upload error.
	 *
	 * @param int $code UPLOAD_ERR_* code.
	 * @return string
	 */
	private function upload_error_message( $code ) {
		switch ( $code ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return 'The server rejected the upload chunk because it exceeds upload_max_filesize/post_max_size. Reload the page and retry.';
			case UPLOAD_ERR_PARTIAL:
				return 'The chunk was only partially uploaded. Please retry.';
			case UPLOAD_ERR_NO_FILE:
				return 'No chunk data received (request body may exceed post_max_size).';
			case UPLOAD_ERR_NO_TMP_DIR:
				return 'Server temporary upload directory is missing.';
			case UPLOAD_ERR_CANT_WRITE:
				return 'Server failed to write the chunk to disk.';
			default:
				return 'Chunk upload failed.';
		}
	}

	/**
	 * Parse size string to bytes.
	 *
	 * @param string $size Size string (e.g., '100M').
	 * @return int Size in bytes.
	 */
	private function parse_size( $size ) {
		if ( empty( $size ) ) {
			return PHP_INT_MAX;
		}

		$size = strtoupper( trim( $size ) );
		$units = array( 'B' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824 );
		$unit = $size[ strlen( $size ) - 1 ];
		$value = intval( $size );

		return isset( $units[ $unit ] ) ? $value * $units[ $unit ] : $value;
	}

	/**
	 * Save upload metadata to file.
	 *
	 * @param string $upload_id Upload ID.
	 * @param array  $metadata Metadata to save.
	 * @return void
	 */
	private function save_upload_metadata( $upload_id, $metadata = null ) {
		if ( $metadata !== null ) {
			$this->upload_metadata[ $upload_id ] = $metadata;
		}

		$metadata_file = $this->temp_dir . '/' . $upload_id . '/metadata.json';
		file_put_contents( $metadata_file, json_encode( $this->upload_metadata[ $upload_id ] ) );
	}

	/**
	 * Load upload metadata from file.
	 *
	 * @param string $upload_id Upload ID.
	 * @return array|false Metadata or false if not found.
	 */
	private function load_upload_metadata( $upload_id ) {
		$metadata_file = $this->temp_dir . '/' . $upload_id . '/metadata.json';

		if ( ! file_exists( $metadata_file ) ) {
			return false;
		}

		$metadata = json_decode( file_get_contents( $metadata_file ), true );

		if ( ! is_array( $metadata ) ) {
			return false;
		}

		$this->upload_metadata[ $upload_id ] = $metadata;

		return $metadata;
	}

	/**
	 * Cleanup expired uploads.
	 *
	 * @param int $max_age Maximum age in seconds.
	 * @return int Number of uploads cleaned up.
	 */
	public function cleanup_expired_uploads( $max_age = 86400 ) {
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
						$metadata = json_decode( file_get_contents( $metadata_file ), true );
						if ( isset( $metadata['created_at'] ) && $metadata['created_at'] < $cutoff_time ) {
							$this->remove_upload_directory( $item->getPathname() );
							$count++;
						}
					}
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error cleaning expired uploads: ' . $e->getMessage() );
		}

		return $count;
	}

	/**
	 * Remove upload directory.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	private function remove_upload_directory( $directory ) {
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
			crateship_log_error( 'Error removing upload directory: ' . $e->getMessage() );
		}
	}

	/**
	 * Get upload metadata.
	 *
	 * @param string $upload_id Upload ID.
	 * @return array|false Metadata or false if not found.
	 */
	public function get_upload_metadata( $upload_id ) {
		return $this->load_upload_metadata( $upload_id );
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
