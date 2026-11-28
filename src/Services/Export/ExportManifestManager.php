<?php
/**
 * ExportManifestManager
 *
 * Manages export manifest file for chunked file operations.
 * Stores file list on filesystem instead of in memory/transients.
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
 * ExportManifestManager Class
 */
class ExportManifestManager {

	/**
	 * Manifest directory.
	 *
	 * @var string
	 */
	private $manifest_dir;

	/**
	 * Manifest file path.
	 *
	 * @var string
	 */
	private $manifest_path;

	/**
	 * Session ID.
	 *
	 * @var string
	 */
	private $session_id;

	/**
	 * Total files in manifest.
	 *
	 * @var int
	 */
	private $total_files = 0;

	/**
	 * Total size of files in manifest.
	 *
	 * @var int
	 */
	private $total_size = 0;

	/**
	 * Manifest complete flag.
	 *
	 * @var bool
	 */
	private $manifest_complete = false;

	/**
	 * Manifest complete marker file path.
	 *
	 * @var string
	 */
	private $manifest_complete_path;

	/**
	 * Constructor.
	 *
	 * @param string $session_id Session ID.
	 * @param string $temp_dir Temporary directory.
	 */
	public function __construct( $session_id, $temp_dir ) {
		$this->session_id = $session_id;
		$this->manifest_dir = $temp_dir . '/' . $session_id;
		$this->manifest_path = $this->manifest_dir . '/manifest.jsonl';
		$this->manifest_complete_path = $this->manifest_dir . '/manifest_complete.flag';

		// Ensure manifest directory exists.
		if ( ! file_exists( $this->manifest_dir ) ) {
			if ( ! wp_mkdir_p( $this->manifest_dir ) ) {
				crateship_debug_log( '[Manifest] Failed to create manifest directory: ' . $this->manifest_dir );
				throw new StorageException( 'Failed to create manifest directory: ' . $this->manifest_dir, 5002 );
			}
		}

		// Check if manifest is already complete.
		$this->manifest_complete = file_exists( $this->manifest_complete_path );
	}

	/**
	 * Create manifest from directory scan.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $excludes Exclusion patterns.
	 * @param string $destination_dir Export destination (for self-copy detection).
	 * @return int Number of files added to manifest.
	 */
	public function create_manifest( $directory, $excludes = array(), $destination_dir = '' ) {
		$caller = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 )[1]['class'] . '::' . debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 )[1]['function'];
		$timestamp = gmdate( 'Y-m-d H:i:s' );
		
		crateship_log_error( '[Manifest] create_manifest() called' );
		crateship_log_error( '[Manifest] Timestamp: ' . $timestamp );
		crateship_log_error( '[Manifest] Session: ' . $this->session_id );
		crateship_log_error( '[Manifest] Caller: ' . $caller );
		crateship_log_error( '[Manifest] Directory: ' . $directory );
		crateship_log_error( '[Manifest] Existing manifest: ' . ( file_exists( $this->manifest_path ) ? 'yes' : 'no' ) );
		crateship_log_error( '[Manifest] Manifest already complete: ' . ( $this->manifest_complete ? 'yes' : 'no' ) );
		
		// If manifest is already complete, skip regeneration.
		if ( $this->manifest_complete && file_exists( $this->manifest_path ) ) {
			$total_entries = $this->get_total_files();
			crateship_log_error( '[Manifest] Manifest generation skipped - already complete' );
			crateship_log_error( '[Manifest] Total manifest entries: ' . $total_entries );
			return 0; // Return 0 since no files were added this scan
		}
		
		crateship_log_error( '[Manifest] Excludes: ' . json_encode( $excludes ) );
		crateship_log_error( '[Manifest] Destination dir: ' . $destination_dir );
		
		try {
			// Track starting count to calculate incremental addition.
			$files_before = file_exists( $this->manifest_path ) ? $this->get_total_files() : 0;

			// Append to existing manifest instead of overwriting.
			// This allows scanning multiple directories and combining results.
			$mode = file_exists( $this->manifest_path ) ? 'a' : 'w';
			$this->total_files = $files_before;
			$this->total_size = file_exists( $this->manifest_path ) ? $this->get_total_size() : 0;
			$handle = fopen( $this->manifest_path, $mode );

			if ( ! $handle ) {
				throw new StorageException( 'Failed to create manifest file.', 5001 );
			}

			try {
				$iterator = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::SELF_FIRST
				);

				foreach ( $iterator as $item ) {
					// Only include files in the manifest.
					// Directories are created automatically by wp_mkdir_p() during file copy.
					if ( ! $item->isFile() || $item->isLink() ) {
						continue;
					}

					// Relative path inside the package (uploads/, themes/ or plugins/).
					$absolute_path = $item->getPathname();

					// Never export this plugin's own data folder (temp files, backups, logs).
					$own_data_root = trailingslashit( wp_normalize_path( dirname( untrailingslashit( CRATESHIP_DATA_DIR ) ) ) );
					if ( 0 === strpos( wp_normalize_path( $absolute_path ), $own_data_root ) ) {
						continue;
					}
					$relative_path = crateship_package_relative_path( $absolute_path );

					// Never emit absolute paths or files outside the package roots (e.g. WP core).
					if ( '' === $relative_path ) {
						continue;
					}

					// Only plugins/, themes/ and uploads/ belong in a migration package.
					$top = strtok( $relative_path, '/' );
					if ( ! in_array( $top, array( 'plugins', 'themes', 'uploads' ), true ) ) {
						continue;
					}

					// Check if excluded.
					if ( $this->is_excluded( $relative_path, $excludes ) ) {
						continue;
					}

					// Detect and exclude export destination to prevent self-copying.
					if ( ! empty( $destination_dir ) ) {
						$real_source = realpath( $item->getPathname() );
						$real_dest = realpath( $destination_dir );
						if ( $real_source && $real_dest && strpos( $real_source, $real_dest ) === 0 ) {
							continue;
						}
					}

					$entry = array(
						'relative_path' => $relative_path,
						'absolute_path' => $absolute_path,
						'size' => $item->getSize(),
					);

					fwrite( $handle, json_encode( $entry ) . "\n" );

					$this->total_files++;
					$this->total_size += $item->getSize();
				}

				fclose( $handle );

				// Calculate incremental addition (files added this scan only).
				$files_added_this_scan = $this->total_files - $files_before;

				crateship_log_error( '[Crateship] ExportManifestManager::create_manifest() - Files before scan: ' . $files_before );
				crateship_log_error( '[Crateship] ExportManifestManager::create_manifest() - Files added this scan: ' . $files_added_this_scan );
				crateship_log_error( '[Crateship] ExportManifestManager::create_manifest() - Total files in manifest: ' . $this->total_files );
				crateship_log_error( '[Crateship] ExportManifestManager::create_manifest() - Total size: ' . $this->total_size );

			} catch ( \Exception $e ) {
				fclose( $handle );
				throw new StorageException( 'Error creating manifest: ' . $e->getMessage(), 5002 );
			}

			// Return incremental count (files added this scan only), not cumulative total.
			return $this->total_files - $files_before;
		} catch ( \Exception $e ) {
			throw $e;
		}
	}

	/**
	 * Get files from manifest starting from position.
	 *
	 * @param int $start_position Starting position.
	 * @param int $count Number of files to retrieve.
	 * @return array Array of file entries.
	 */
	public function get_files( $start_position = 0, $count = 100 ) {
		$files = array();

		if ( ! file_exists( $this->manifest_path ) ) {
			return $files;
		}

		$handle = fopen( $this->manifest_path, 'r' );

		if ( ! $handle ) {
			return $files;
		}

		$current_line = 0;
		$collected = 0;

		while ( ( $line = fgets( $handle ) ) !== false ) {
			if ( $current_line >= $start_position && $collected < $count ) {
				$entry = json_decode( trim( $line ), true );
				if ( $entry && $this->validate_entry( $entry ) ) {
					$files[] = $entry;
					$collected++;
				}
			}

			$current_line++;

			if ( $collected >= $count ) {
				break;
			}
		}

		fclose( $handle );

		return $files;
	}

	/**
	 * Validate manifest entry.
	 *
	 * @param array $entry Entry to validate.
	 * @return bool True if valid.
	 */
	private function validate_entry( $entry ) {
		$required_keys = array( 'relative_path', 'absolute_path' );

		foreach ( $required_keys as $key ) {
			if ( ! isset( $entry[ $key ] ) ) {
				return false;
			}
		}

		// is_directory is optional for backward compatibility.
		// Old manifests may contain it, new manifests do not.
		// If not present, default to false (file).
		// If present, ignore it (all entries are now files).
		if ( ! isset( $entry['is_directory'] ) ) {
			$entry['is_directory'] = false;
		}

		// Check if source file exists (optional, may have been deleted).
		if ( ! empty( $entry['absolute_path'] ) && ! file_exists( $entry['absolute_path'] ) ) {
			// Log warning but allow - file may have been deleted after scan.
			crateship_log_error( sprintf( 'Manifest file not found: %s', $entry['absolute_path'] ) );
		}

		return true;
	}

	/**
	 * Get total files in manifest.
	 *
	 * @return int Total files.
	 */
	public function get_total_files() {
		if ( $this->total_files > 0 ) {
			return $this->total_files;
		}

		if ( ! file_exists( $this->manifest_path ) ) {
			return 0;
		}

		// Count lines in manifest.
		$handle = fopen( $this->manifest_path, 'r' );
		$count = 0;

		while ( fgets( $handle ) !== false ) {
			$count++;
		}

		fclose( $handle );

		$this->total_files = $count;
		return $count;
	}

	/**
	 * Get total size of files in manifest.
	 *
	 * @return int Total size in bytes.
	 */
	public function get_total_size() {
		return $this->total_size;
	}

	/**
	 * Get manifest path.
	 *
	 * @return string Manifest path.
	 */
	public function get_manifest_path() {
		return $this->manifest_path;
	}

	/**
	 * Delete manifest.
	 *
	 * @return void
	 */
	public function delete_manifest() {
		if ( file_exists( $this->manifest_path ) ) {
			unlink( $this->manifest_path );
		}

		// Remove manifest complete flag.
		if ( file_exists( $this->manifest_complete_path ) ) {
			unlink( $this->manifest_complete_path );
		}

		// Remove manifest directory if empty.
		if ( file_exists( $this->manifest_dir ) && $this->is_dir_empty( $this->manifest_dir ) ) {
			rmdir( $this->manifest_dir );
		}
	}

	/**
	 * Mark manifest as complete.
	 *
	 * @return void
	 */
	public function mark_manifest_complete() {
		crateship_log_error( '[Manifest] Marking manifest as complete for session: ' . $this->session_id );
		
		// Create the complete flag file.
		file_put_contents( $this->manifest_complete_path, time() );
		
		$this->manifest_complete = true;
		
		crateship_log_error( '[Manifest] Manifest marked complete. Total entries: ' . $this->get_total_files() );
	}

	/**
	 * Check if directory is empty.
	 *
	 * @param string $dir Directory path.
	 * @return bool True if empty.
	 */
	private function is_dir_empty( $dir ) {
		$handle = opendir( $dir );

		while ( false !== ( $entry = readdir( $handle ) ) ) {
			if ( $entry != '.' && $entry != '..' ) {
				closedir( $handle );
				return false;
			}
		}

		closedir( $handle );
		return true;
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
}
