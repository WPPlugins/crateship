<?php
/**
 * DownloadController
 *
 * Handles secure file downloads with resume support.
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
 * DownloadController Class
 */
class DownloadController {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Allowed download directories.
	 *
	 * @var array
	 */
	private $allowed_directories = array();

	/**
	 * Cleanup after download.
	 *
	 * @var bool
	 */
	private $cleanup_after_download = true;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;

		// Set allowed directories.
		$this->allowed_directories = array(
			CRATESHIP_DATA_DIR . 'backups',
			CRATESHIP_DATA_DIR . 'temp',
		);
	}

	/**
	 * Initialize the controller.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_ajax_crateship_download', array( $this, 'handle_download' ) );
	}

	/**
	 * Handle download request.
	 *
	 * @return void
	 */
	public function handle_download() {
		// Verify nonce.
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'crateship_download' ) ) {
			$this->send_error( 'Security check failed.', 403 );
			return;
		}

		// Check permissions.
		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			$this->send_error( 'Insufficient permissions.', 403 );
			return;
		}

		// Get file path.
		$requested_file = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		$file_path = $this->sanitize_file_path( $requested_file );

		crateship_log_error( 'DownloadController::handle_download() - Requested file: ' . $requested_file . ', Resolved file: ' . $file_path );

		if ( empty( $file_path ) ) {
			$this->send_error( 'File path not provided.', 400 );
			return;
		}

		// Validate file path.
		$validation_result = $this->validate_file_path( $file_path );
		crateship_log_error( 'DownloadController::handle_download() - Validation result: ' . ( $validation_result ? 'passed' : 'failed' ) );

		if ( ! $validation_result ) {
			$this->send_error( 'Invalid file path.', 403 );
			return;
		}

		// Check if file exists.
		if ( ! file_exists( $file_path ) ) {
			$this->send_error( 'File not found.', 404 );
			return;
		}

		// Check if file is readable.
		if ( ! is_readable( $file_path ) ) {
			$this->send_error( 'File is not readable.', 403 );
			return;
		}

		// Perform download.
		$this->download_file( $file_path );
	}

	/**
	 * Download file with resume support.
	 *
	 * @param string $file_path File path.
	 * @return void
	 */
	private function download_file( $file_path ) {
		$file_size = filesize( $file_path );
		$file_name = basename( $file_path );

		// Clear output buffer.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		// Set headers.
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $file_name . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Accept-Ranges: bytes' );
		header( 'Cache-Control: no-cache, no-store, must-revalidate' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		// Handle resume support.
		$start = 0;
		$end = $file_size - 1;

		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$range = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );
			list( , $range ) = explode( '=', $range, 2 );

			if ( strpos( $range, ',' ) !== false ) {
				// Multiple ranges not supported.
				header( 'HTTP/1.1 416 Requested Range Not Satisfiable' );
				header( 'Content-Range: bytes */' . $file_size );
				exit;
			}

			if ( $range == '-' ) {
				// Last N bytes.
				$start = $file_size - substr( $range, 1 );
			} else {
				$range = explode( '-', $range );
				$start = $range[0];
				$end = isset( $range[1] ) && is_numeric( $range[1] ) ? $range[1] : $file_size - 1;
			}

			// Validate range.
			if ( $start < 0 || $start >= $file_size || $end < $start || $end >= $file_size ) {
				header( 'HTTP/1.1 416 Requested Range Not Satisfiable' );
				header( 'Content-Range: bytes */' . $file_size );
				exit;
			}

			// Send partial content response.
			header( 'HTTP/1.1 206 Partial Content' );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $file_size );
			header( 'Content-Length: ' . ( $end - $start + 1 ) );
		} else {
			// Send full content response.
			header( 'Content-Length: ' . $file_size );
		}

		// Open file.
		$handle = fopen( $file_path, 'rb' );
		if ( ! $handle ) {
			$this->send_error( 'Failed to open file.', 500 );
			return;
		}

		// Seek to start position.
		if ( $start > 0 ) {
			fseek( $handle, $start );
		}

		// Set time limit to avoid timeout.
		set_time_limit( 0 );

		// Output file in chunks.
		$chunk_size = 8192; // 8KB chunks.
		$bytes_sent = 0;
		$total_to_send = $end - $start + 1;

		while ( ! feof( $handle ) && $bytes_sent < $total_to_send ) {
			$bytes_to_read = min( $chunk_size, $total_to_send - $bytes_sent );
			$chunk = fread( $handle, $bytes_to_read );

			if ( $chunk === false ) {
				break;
			}

			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file download stream, not HTML.
			$bytes_sent += strlen( $chunk );

			// Flush output buffer.
			if ( ob_get_level() > 0 ) {
				ob_flush();
			}
			flush();
		}

		// Close file.
		fclose( $handle );

		// Cleanup after download if enabled.
		if ( $this->cleanup_after_download ) {
			$this->cleanup_file( $file_path );
		}

		exit;
	}

	/**
	 * Validate file path.
	 *
	 * @param string $file_path File path.
	 * @return bool True if valid.
	 */
	private function validate_file_path( $file_path ) {
		// Resolve real path.
		$real_path = realpath( $file_path );

		if ( $real_path === false ) {
			return false;
		}

		// Check if file is in allowed directory.
		foreach ( $this->allowed_directories as $allowed_dir ) {
			$real_allowed_dir = realpath( $allowed_dir );
			if ( $real_allowed_dir !== false && strpos( $real_path, $real_allowed_dir ) === 0 ) {
				// Ensure the resolved path starts with the allowed directory.
				// Use strict comparison with directory separator to prevent partial matches.
				$allowed_dir_with_sep = rtrim( $real_allowed_dir, '/' ) . '/';
				$path_with_sep = rtrim( $real_path, '/' ) . '/';
				if ( strpos( $path_with_sep, $allowed_dir_with_sep ) === 0 ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Sanitize file path.
	 *
	 * @param string $file_path File path.
	 * @return string Sanitized path.
	 */
	private function sanitize_file_path( $file_path ) {
		// Remove any directory traversal attempts.
		$file_path = str_replace( '..', '', $file_path );

		// Normalize slashes.
		$file_path = str_replace( '\\', '/', $file_path );

		// Remove duplicate slashes.
		$file_path = preg_replace( '/\/+/', '/', $file_path );

		// Remove leading slash for relative paths.
		$file_path = ltrim( $file_path, '/' );

		// Convert relative plugin paths to absolute paths.
		// If path doesn't start with /, it's relative to plugin directory.
		if ( ! empty( $file_path ) && strpos( $file_path, '/' ) !== 0 ) {
			$file_path = CRATESHIP_DATA_DIR . $file_path;
		}

		return $file_path;
	}

	/**
	 * Cleanup file after download.
	 *
	 * @param string $file_path File path.
	 * @return void
	 */
	private function cleanup_file( $file_path ) {
		if ( file_exists( $file_path ) ) {
			unlink( $file_path );
		}

		// Cleanup empty parent directories.
		$parent_dir = dirname( $file_path );
		while ( $parent_dir !== rtrim( CRATESHIP_DATA_DIR, "/" ) && $this->is_directory_empty( $parent_dir ) ) {
			rmdir( $parent_dir );
			$parent_dir = dirname( $parent_dir );
		}
	}

	/**
	 * Check if directory is empty.
	 *
	 * @param string $directory Directory path.
	 * @return bool True if empty.
	 */
	private function is_directory_empty( $directory ) {
		if ( ! file_exists( $directory ) ) {
			return true;
		}

		try {
			$iterator = new \FilesystemIterator( $directory, \FilesystemIterator::SKIP_DOTS );
			return ! $iterator->valid();
		} catch ( \Exception $e ) {
			return true;
		}
	}

	/**
	 * Send error response.
	 *
	 * @param string $message Error message.
	 * @param int    $code HTTP status code.
	 * @return void
	 */
	private function send_error( $message, $code = 500 ) {
		status_header( $code );
		wp_send_json_error( array(
			'message' => $message,
			'code' => $code,
		) );
	}

	/**
	 * Generate download URL.
	 *
	 * @param string $file_path File path.
	 * @return string Download URL.
	 */
	public function generate_download_url( $file_path ) {
		if ( ! $this->validate_file_path( $file_path ) ) {
			return '';
		}

		$nonce = wp_create_nonce( 'crateship_download' );
		$relative_path = str_replace( CRATESHIP_DATA_DIR, '', $file_path );
		$relative_path = ltrim( $relative_path, '/\\' );

		return add_query_arg( array(
			'action' => 'crateship_download',
			'file' => $relative_path,
			'nonce' => $nonce,
		), admin_url( 'admin-ajax.php' ) );
	}

	/**
	 * Set cleanup after download.
	 *
	 * @param bool $cleanup Whether to cleanup.
	 * @return void
	 */
	public function set_cleanup_after_download( $cleanup ) {
		$this->cleanup_after_download = (bool) $cleanup;
	}

	/**
	 * Add allowed directory.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	public function add_allowed_directory( $directory ) {
		$real_path = realpath( $directory );
		if ( $real_path !== false && ! in_array( $real_path, $this->allowed_directories, true ) ) {
			$this->allowed_directories[] = $real_path;
		}
	}

	/**
	 * Remove allowed directory.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	public function remove_allowed_directory( $directory ) {
		$real_path = realpath( $directory );
		if ( $real_path !== false ) {
			$key = array_search( $real_path, $this->allowed_directories, true );
			if ( false !== $key ) {
				unset( $this->allowed_directories[ $key ] );
				$this->allowed_directories = array_values( $this->allowed_directories );
			}
		}
	}

	/**
	 * Get allowed directories.
	 *
	 * @return array
	 */
	public function get_allowed_directories() {
		return $this->allowed_directories;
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
