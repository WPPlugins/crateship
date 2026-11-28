<?php
/**
 * FileExportService
 *
 * Copies files with permission and timestamp preservation.
 *
 * @package Crateship\Services\Export
 */

namespace Crateship\Services\Export;

use Crateship\Exceptions\StorageException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FileExportService Class
 */
class FileExportService {

	/**
	 * Source directory.
	 *
	 * @var string
	 */
	private $source_dir;

	/**
	 * Destination directory.
	 *
	 * @var string
	 */
	private $destination_dir;

	/**
	 * Files to copy.
	 *
	 * @var array
	 */
	private $files = array();

	/**
	 * Excluded files/directories.
	 *
	 * @var array
	 */
	private $excludes = array();

	/**
	 * Chunk size for processing.
	 *
	 * @var int
	 */
	private $chunk_size = 100;

	/**
	 * Current position in file list.
	 *
	 * @var int
	 */
	private $current_position = 0;

	/**
	 * Total files to process.
	 *
	 * @var int
	 */
	private $total_files = 0;

	/**
	 * Manifest manager.
	 *
	 * @var ExportManifestManager
	 */
	private $manifest_manager;

	/**
	 * Copy statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Constructor.
	 *
	 * @param string $source_dir Source directory.
	 * @param string $destination_dir Destination directory.
	 */
	public function __construct( $source_dir = '', $destination_dir = '' ) {
		$this->source_dir = $source_dir;
		$this->destination_dir = $destination_dir;
	}

	/**
	 * Set source directory.
	 *
	 * @param string $directory Source directory.
	 * @return void
	 */
	public function set_source_dir( $directory ) {
		$this->source_dir = rtrim( $directory, '/\\' );
	}

	/**
	 * Set destination directory.
	 *
	 * @param string $directory Destination directory.
	 * @return void
	 */
	public function set_destination_dir( $directory ) {
		$this->destination_dir = rtrim( $directory, '/\\' );
	}

	/**
	 * Set files to copy.
	 *
	 * @param array $files List of files/directories to copy.
	 * @return void
	 */
	public function set_files( $files ) {
		$this->files = $files;
	}

	/**
	 * Set excluded files/directories.
	 *
	 * @param array $excludes List of files/directories to exclude.
	 * @return void
	 */
	public function set_excludes( $excludes ) {
		$this->excludes = $excludes;
	}

	/**
	 * Set chunk size.
	 *
	 * @param int $size Number of files to process per chunk.
	 * @return void
	 */
	public function set_chunk_size( $size ) {
		// Use constant if not provided or zero.
		if ( $size === null || $size === 0 ) {
			$size = defined( 'CRATESHIP_FILE_CHUNK_SIZE' ) ? CRATESHIP_FILE_CHUNK_SIZE : 100;
		}
		$this->chunk_size = max( 1, min( 500, (int) $size ) );
	}

	/**
	 * Set current position.
	 *
	 * @param int $position Current position in file list.
	 * @return void
	 */
	public function set_current_position( $position ) {
		$this->current_position = max( 0, (int) $position );
	}

	/**
	 * Get current position.
	 *
	 * @return int
	 */
	public function get_current_position() {
		return $this->current_position;
	}

	/**
	 * Get total files.
	 *
	 * @return int
	 */
	public function get_total_files() {
		if ( $this->manifest_manager ) {
			return $this->manifest_manager->get_total_files();
		}
		return $this->total_files;
	}

	/**
	 * Set manifest manager.
	 *
	 * @param ExportManifestManager $manifest_manager Manifest manager.
	 * @return void
	 */
	public function set_manifest_manager( $manifest_manager ) {
		$this->manifest_manager = $manifest_manager;
	}

	/**
	 * Set progress callback.
	 *
	 * @param callable $callback Progress callback function.
	 * @return void
	 */
	public function set_progress_callback( $callback ) {
		if ( is_callable( $callback ) ) {
			$this->progress_callback = $callback;
		}
	}

	/**
	 * Scan and build file list (delegated to manifest manager).
	 *
	 * @param array $options Scan options.
	 * @return int Number of files.
	 */
	public function scan_files( $options = array() ) {
		try {
			$defaults = array(
				'excludes' => array(),
				'recursive' => true,
			);

			$options = wp_parse_args( $options, $defaults );

			// Override with class settings if provided.
			if ( ! empty( $this->excludes ) ) {
				$options['excludes'] = $this->excludes;
			}

			// Validate source directory.
			if ( empty( $this->source_dir ) ) {
				throw new StorageException( 'Source directory not set.', 5002 );
			}

			if ( ! file_exists( $this->source_dir ) ) {
				throw new StorageException( sprintf( 'Source directory does not exist: %s', $this->source_dir ), 5004 );
			}

			// Build file list using manifest manager.
			if ( ! $this->manifest_manager ) {
				throw new StorageException( 'Manifest manager not set.', 5002 );
			}

			$this->total_files = $this->manifest_manager->create_manifest(
				$this->source_dir,
				$options['excludes'],
				$this->destination_dir
			);

			return $this->total_files;
		} catch ( \Exception $e ) {
			crateship_debug_log( '[EXCEPTION] FileExportService::scan_files() threw: ' . get_class( $e ) );
			crateship_debug_log( '[EXCEPTION] Message: ' . $e->getMessage() );
			crateship_debug_log( '[EXCEPTION] File: ' . $e->getFile() );
			crateship_debug_log( '[EXCEPTION] Line: ' . $e->getLine() );
			crateship_debug_log( '[EXCEPTION] Stack trace: ' . $e->getTraceAsString() );
			throw $e;
		}
	}


	/**
	 * Copy files (chunked/resumable).
	 *
	 * @param array $options Copy options.
	 * @return array Copy results.
	 * @throws StorageException If copy fails.
	 */
	public function copy( $options = array() ) {
		try {
			crateship_log_error( 'FileExportService::copy() - Starting copy operation' );
			crateship_log_error( 'FileExportService::copy() - source_dir=' . $this->source_dir );
			crateship_log_error( 'FileExportService::copy() - destination_dir=' . $this->destination_dir );
			crateship_log_error( 'FileExportService::copy() - destination_dir exists=' . ( file_exists( $this->destination_dir ) ? 'yes' : 'no' ) );

			$defaults = array(
				'preserve_permissions' => true,
				'preserve_timestamps' => true,
				'files' => array(),
				'excludes' => array(),
				'recursive' => true,
			);

			$options = wp_parse_args( $options, $defaults );

			// Override with class settings if provided.
			if ( ! empty( $this->files ) ) {
				$options['files'] = $this->files;
			}
			if ( ! empty( $this->excludes ) ) {
				$options['excludes'] = $this->excludes;
			}

			// Validate directories.
			if ( empty( $this->source_dir ) ) {
				throw new StorageException( 'Source directory not set.', 5002 );
			}

			if ( ! file_exists( $this->source_dir ) ) {
				throw new StorageException( sprintf( 'Source directory does not exist: %s', $this->source_dir ), 5004 );
			}

			if ( empty( $this->destination_dir ) ) {
				throw new StorageException( 'Destination directory not set.', 5002 );
			}

			// Create destination directory if it doesn't exist.
			if ( ! file_exists( $this->destination_dir ) ) {
				crateship_log_error( 'FileExportService::copy() - Creating destination directory: ' . $this->destination_dir );
				if ( ! wp_mkdir_p( $this->destination_dir ) ) {
					throw new StorageException( sprintf( 'Failed to create destination directory: %s', $this->destination_dir ), 5001 );
				}
				crateship_log_error( 'FileExportService::copy() - Destination directory created successfully' );
			}

			// Initialize statistics.
			$this->stats = array(
				'total_files' => 0,
				'copied_files' => 0,
				'skipped_files' => 0,
				'failed_files' => 0,
				'total_size' => 0,
				'copied_size' => 0,
				'start_time' => microtime( true ),
				'end_time' => 0,
				'chunk_execution_time' => 0,
				'memory_usage' => memory_get_usage( true ),
			);

			// If manifest not created, scan first.
			if ( $this->manifest_manager && $this->total_files === 0 ) {
				$this->scan_files( $options );
			}

			// Get files from manifest.
			if ( $this->manifest_manager ) {
				$files = $this->manifest_manager->get_files( $this->current_position, $this->chunk_size );
				$this->total_files = $this->manifest_manager->get_total_files();
				crateship_debug_log( '[FileExportService] current_position=' . $this->current_position . ', chunk_size=' . $this->chunk_size );
				crateship_debug_log( '[FileExportService] Got ' . count( $files ) . ' files from manifest, total_files=' . $this->total_files );
				crateship_debug_log( '[FileExportService] destination_dir=' . $this->destination_dir );
			} else {
				$files = array();
				crateship_debug_log( '[FileExportService] No manifest manager, files array empty' );
			}

			// Process chunk of files.
			foreach ( $files as $file_info ) {
				$source_path = $file_info['absolute_path'];
				$dest_path = $this->destination_dir . '/' . $file_info['relative_path'];

				// Create parent directory and copy the file.
				// Manifest now contains only files, no directory entries.
				// Parent directories are created automatically by copy_file().
				$this->copy_file( $source_path, $dest_path, $options );

				$this->current_position++;
			}

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );
			$this->stats['chunk_execution_time'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );
			$this->stats['memory_usage'] = memory_get_usage( true );
			$this->stats['current_position'] = $this->current_position;
			$this->stats['total_files'] = $this->total_files;
			$this->stats['is_complete'] = ( $this->current_position >= $this->total_files );

			// Log performance data.
			crateship_log_performance( array(
				'phase' => 'file_copy',
				'files_processed' => count( $files ),
				'chunk_execution_time' => $this->stats['chunk_execution_time'],
				'memory_usage' => $this->stats['memory_usage'],
				'current_position' => $this->current_position,
				'total_files' => $this->total_files,
			) );

			return array(
				'success' => true,
				'statistics' => $this->stats,
				'current_position' => $this->current_position,
				'total_files' => $this->total_files,
				'is_complete' => $this->stats['is_complete'],
				'manifest_path' => $this->manifest_manager ? $this->manifest_manager->get_manifest_path() : '',
			);
		} catch ( \Exception $e ) {
			crateship_debug_log( '[EXCEPTION] FileExportService::copy() threw: ' . get_class( $e ) );
			crateship_debug_log( '[EXCEPTION] Message: ' . $e->getMessage() );
			crateship_debug_log( '[EXCEPTION] File: ' . $e->getFile() );
			crateship_debug_log( '[EXCEPTION] Line: ' . $e->getLine() );
			crateship_debug_log( '[EXCEPTION] Stack trace: ' . $e->getTraceAsString() );
			throw $e;
		}
	}

	/**
	 * Copy single file.
	 *
	 * @param string $source Source file.
	 * @param string $destination Destination file.
	 * @param array  $options Copy options.
	 * @return void
	 */
	private function copy_file( $source, $destination, $options ) {
		// Create destination directory if needed.
		$dest_dir = dirname( $destination );
		if ( ! file_exists( $dest_dir ) ) {
			if ( ! wp_mkdir_p( $dest_dir ) ) {
				$this->stats['failed_files']++;
				crateship_log_error( sprintf( 'Failed to create directory: %s', $dest_dir ) );
				return;
			}
		}

		// Never copy through a symlink (it could point at a file outside the site).
		if ( is_link( $source ) ) {
			return;
		}

		// Copy file.
		if ( ! copy( $source, $destination ) ) {
			$this->stats['failed_files']++;
			crateship_log_error( sprintf( 'Failed to copy file: %s to %s', $source, $destination ) );
			return;
		}

		// Preserve permissions if requested.
		if ( $options['preserve_permissions'] ) {
			$this->preserve_permissions( $source, $destination );
		}

		// Preserve timestamp if requested.
		if ( $options['preserve_timestamps'] ) {
			$this->preserve_timestamp( $source, $destination );
		}

		// Update statistics.
		$this->stats['copied_files']++;
		$file_size = filesize( $source );
		$this->stats['copied_size'] += $file_size;

		// Trigger progress callback.
		$this->trigger_progress( 'file_copied', array(
			'source' => $source,
			'destination' => $destination,
			'size' => $file_size,
		) );
	}

	/**
	 * Preserve file permissions.
	 *
	 * @param string $source Source path.
	 * @param string $destination Destination path.
	 * @return bool True if successful.
	 */
	private function preserve_permissions( $source, $destination ) {
		if ( ! function_exists( 'fileperms' ) || ! function_exists( 'chmod' ) ) {
			return false;
		}

		$perms = fileperms( $source );
		if ( false === $perms ) {
			return false;
		}

		return chmod( $destination, $perms );
	}

	/**
	 * Preserve file timestamp.
	 *
	 * @param string $source Source path.
	 * @param string $destination Destination path.
	 * @return bool True if successful.
	 */
	private function preserve_timestamp( $source, $destination ) {
		if ( ! function_exists( 'filemtime' ) || ! function_exists( 'touch' ) ) {
			return false;
		}

		$mtime = filemtime( $source );
		if ( false === $mtime ) {
			return false;
		}

		$atime = fileatime( $source );
		if ( false === $atime ) {
			$atime = $mtime;
		}

		return touch( $destination, $mtime, $atime );
	}

	/**
	 * Check if item is excluded.
	 *
	 * @param string $name Item name.
	 * @param array  $excludes Exclusion list.
	 * @return bool True if excluded.
	 */
	private function is_excluded( $name, $excludes ) {
		foreach ( $excludes as $exclude ) {
			if ( $name === $exclude ) {
				return true;
			}
			if ( strpos( $name, $exclude ) === 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Trigger progress callback.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @return void
	 */
	private function trigger_progress( $event, $data = array() ) {
		if ( is_callable( $this->progress_callback ) ) {
			call_user_func( $this->progress_callback, $event, $data, $this->stats );
		}
	}

	/**
	 * Get copy statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array();
	}

	/**
	 * Get source directory.
	 *
	 * @return string
	 */
	public function get_source_dir() {
		return $this->source_dir;
	}

	/**
	 * Get destination directory.
	 *
	 * @return string
	 */
	public function get_destination_dir() {
		return $this->destination_dir;
	}
}
