<?php
/**
 * ZipExtractor
 *
 * Safely extracts ZIP archives with Zip Slip protection and permission preservation.
 *
 * @package Crateship\Services\Serialization
 */

namespace Crateship\Services\Serialization;

use Crateship\Exceptions\StorageException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ZipExtractor Class
 */
class ZipExtractor {

	/**
	 * ZipArchive instance.
	 *
	 * @var \ZipArchive
	 */
	private $zip;

	/**
	 * Archive path.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Destination directory.
	 *
	 * @var string
	 */
	private $destination_dir;

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Extraction statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Preserve permissions.
	 *
	 * @var bool
	 */
	private $preserve_permissions = true;

	/**
	 * Overwrite existing files.
	 *
	 * @var bool
	 */
	private $overwrite = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->zip = new \ZipArchive();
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
	 * Set preserve permissions.
	 *
	 * @param bool $preserve Whether to preserve permissions.
	 * @return void
	 */
	public function set_preserve_permissions( $preserve ) {
		$this->preserve_permissions = (bool) $preserve;
	}

	/**
	 * Set overwrite.
	 *
	 * @param bool $overwrite Whether to overwrite existing files.
	 * @return void
	 */
	public function set_overwrite( $overwrite ) {
		$this->overwrite = (bool) $overwrite;
	}

	/**
	 * Extract archive.
	 *
	 * @param string $archive_path Path to ZIP archive.
	 * @param string $destination_dir Destination directory.
	 * @param array  $options Extraction options.
	 * @return array Extraction results.
	 * @throws StorageException If extraction fails.
	 */
	public function extract( $archive_path, $destination_dir, $options = array() ) {
		$defaults = array(
			'preserve_permissions' => true,
			'overwrite' => false,
			'exclude_patterns' => array(),
		);

		$options = wp_parse_args( $options, $defaults );

		// Override with class settings.
		if ( isset( $this->preserve_permissions ) ) {
			$options['preserve_permissions'] = $this->preserve_permissions;
		}
		if ( isset( $this->overwrite ) ) {
			$options['overwrite'] = $this->overwrite;
		}

		$this->archive_path = $archive_path;
		$this->destination_dir = rtrim( $destination_dir, '/\\' );

		// Initialize statistics.
		$this->stats = array(
			'total_files' => 0,
			'extracted_files' => 0,
			'skipped_files' => 0,
			'failed_files' => 0,
			'total_size' => 0,
			'extracted_size' => 0,
			'directories_created' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		// Validate archive.
		if ( ! file_exists( $archive_path ) ) {
			throw new StorageException( sprintf( 'Archive does not exist: %s', $archive_path ), 5004 );
		}

		if ( ! is_readable( $archive_path ) ) {
			throw new StorageException( sprintf( 'Archive is not readable: %s', $archive_path ), 5004 );
		}

		// Create destination directory.
		if ( ! file_exists( $destination_dir ) ) {
			if ( ! wp_mkdir_p( $destination_dir ) ) {
				throw new StorageException( sprintf( 'Failed to create destination directory: %s', $destination_dir ), 5001 );
			}
		}

		// Open archive.
		$result = $this->zip->open( $archive_path );
		if ( $result !== true ) {
			throw new StorageException( sprintf( 'Failed to open archive: %s (Error code: %d)', $archive_path, $result ), 5002 );
		}

		// Get total file count.
		$this->stats['total_files'] = $this->zip->numFiles;

		// Trigger progress callback.
		$this->trigger_progress( 'extract_start', array(
			'archive' => $archive_path,
			'destination' => $destination_dir,
			'total_files' => $this->stats['total_files'],
		) );

		// Extract files.
		for ( $i = 0; $i < $this->zip->numFiles; $i++ ) {
			$filename = $this->zip->getNameIndex( $i );

			// Skip if matches exclude pattern.
			if ( $this->is_excluded( $filename, $options['exclude_patterns'] ) ) {
				$this->stats['skipped_files']++;
				continue;
			}

			// Check for Zip Slip attack.
			if ( $this->is_zip_slip( $filename, $destination_dir ) ) {
				$this->stats['failed_files']++;
				crateship_log_error( sprintf( 'Zip Slip attack detected: %s', $filename ) );
				continue;
			}

			// Extract entry.
			$this->extract_entry( $filename, $destination_dir, $options );
		}

		// Close archive.
		$this->zip->close();

		// Finalize statistics.
		$this->stats['end_time'] = microtime( true );
		$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

		// Trigger progress callback.
		$this->trigger_progress( 'extract_complete', array(
			'statistics' => $this->stats,
		) );

		return array(
			'success' => true,
			'destination' => $destination_dir,
			'statistics' => $this->stats,
		);
	}

	/**
	 * Extract single entry.
	 *
	 * @param string $filename Entry name.
	 * @param string $destination_dir Destination directory.
	 * @param array  $options Extraction options.
	 * @return void
	 */
	private function extract_entry( $filename, $destination_dir, $options ) {
		// Build destination path.
		$destination_path = $destination_dir . '/' . $filename;

		// Check if it's a directory.
		if ( substr( $filename, -1 ) === '/' ) {
			// Create directory.
			if ( ! file_exists( $destination_path ) ) {
				if ( ! wp_mkdir_p( $destination_path ) ) {
					$this->stats['failed_files']++;
					crateship_log_error( sprintf( 'Failed to create directory: %s', $destination_path ) );
					return;
				}
				$this->stats['directories_created']++;
			}

			// Preserve permissions if requested.
			if ( $options['preserve_permissions'] ) {
				$this->preserve_directory_permissions( $filename, $destination_path );
			}

			return;
		}

		// It's a file.
		// Check if file already exists.
		if ( file_exists( $destination_path ) && ! $options['overwrite'] ) {
			$this->stats['skipped_files']++;
			return;
		}

		// Create parent directory if needed.
		$parent_dir = dirname( $destination_path );
		if ( ! file_exists( $parent_dir ) ) {
			if ( ! wp_mkdir_p( $parent_dir ) ) {
				$this->stats['failed_files']++;
				crateship_log_error( sprintf( 'Failed to create parent directory: %s', $parent_dir ) );
				return;
			}
			$this->stats['directories_created']++;
		}

		// Extract file.
		$stream = $this->zip->getStream( $filename );
		if ( ! $stream ) {
			$this->stats['failed_files']++;
			crateship_log_error( sprintf( 'Failed to get stream for: %s', $filename ) );
			return;
		}

		// Write file.
		$file_handle = fopen( $destination_path, 'wb' );
		if ( ! $file_handle ) {
			$this->stats['failed_files']++;
			crateship_log_error( sprintf( 'Failed to open file for writing: %s', $destination_path ) );
			fclose( $stream );
			return;
		}

		// Copy stream.
		$bytes_copied = stream_copy_to_stream( $stream, $file_handle );

		fclose( $file_handle );
		fclose( $stream );

		if ( $bytes_copied === false ) {
			$this->stats['failed_files']++;
			crateship_log_error( sprintf( 'Failed to copy stream for: %s', $filename ) );
			if ( file_exists( $destination_path ) ) {
				unlink( $destination_path );
			}
			return;
		}

		// Update statistics.
		$this->stats['extracted_files']++;
		$this->stats['extracted_size'] += $bytes_copied;

		// Preserve permissions if requested.
		if ( $options['preserve_permissions'] ) {
			$this->preserve_file_permissions( $filename, $destination_path );
		}

		// Trigger progress callback.
		$this->trigger_progress( 'file_extracted', array(
			'filename' => $filename,
			'destination' => $destination_path,
			'size' => $bytes_copied,
			'progress' => ( $this->stats['extracted_files'] / $this->stats['total_files'] ) * 100,
		) );
	}

	/**
	 * Check for Zip Slip attack.
	 *
	 * @param string $filename Entry filename.
	 * @param string $destination_dir Destination directory.
	 * @return bool True if Zip Slip detected.
	 */
	private function is_zip_slip( $filename, $destination_dir ) {
		// Reject absolute paths, drive letters, NUL bytes and any ".." segment outright.
		$clean = str_replace( '\\', '/', (string) $filename );
		if ( '' === $clean || false !== strpos( $clean, "\0" ) || '/' === $clean[0] || preg_match( '#^[A-Za-z]:#', $clean ) ) {
			return true;
		}
		foreach ( explode( '/', $clean ) as $segment ) {
			if ( '..' === $segment ) {
				return true;
			}
		}

		// Normalize paths.
		$destination_real = realpath( $destination_dir );
		$destination_path = $destination_real !== false ? $destination_real : $destination_dir;

		// Build full destination path.
		$full_path = $destination_path . '/' . $filename;

		// Resolve the full path.
		$real_path = realpath( $full_path );

		// If path doesn't exist yet, resolve the parent directory.
		if ( $real_path === false ) {
			$parent_dir = dirname( $full_path );
			$real_parent = realpath( $parent_dir );

			if ( $real_parent === false ) {
				// Parent doesn't exist, check if the path tries to escape.
				$normalized = $this->normalize_path( $full_path );
				$normalized_dest = $this->normalize_path( $destination_path );

				return strpos( trailingslashit( $normalized ), trailingslashit( $normalized_dest ) ) !== 0;
			}

			$real_path = $real_parent;
		}

		// Check if the real path is within destination.
		$normalized_real = $this->normalize_path( $real_path );
		$normalized_dest = $this->normalize_path( $destination_path );

		return strpos( trailingslashit( $normalized_real ), trailingslashit( $normalized_dest ) ) !== 0;
	}

	/**
	 * Normalize path.
	 *
	 * @param string $path Path to normalize.
	 * @return string Normalized path.
	 */
	private function normalize_path( $path ) {
		// Convert to forward slashes.
		$path = str_replace( '\\', '/', $path );

		// Remove duplicate slashes.
		$path = preg_replace( '/\/+/', '/', $path );

		// Remove trailing slash.
		$path = rtrim( $path, '/' );

		return $path;
	}

	/**
	 * Preserve file permissions.
	 *
	 * The ZIP entry's stored Unix mode bits are unreliable across
	 * environments — many zip builds (and cross-platform archives) don't
	 * populate them at all, in which case ZipArchive::statIndex() omits the
	 * 'mode' key entirely and it evaluates to 0. Blindly chmod()'ing to 0
	 * makes the file unreadable by anyone, including the very process that
	 * just wrote it. Guard against that by requiring the owner-read bit to
	 * be present; otherwise fall back to a safe default.
	 *
	 * @param string $source_filename Source filename in archive.
	 * @param string $destination_path Destination file path.
	 * @return void
	 */
	private function preserve_file_permissions( $source_filename, $destination_path ) {
		// Get file index.
		$index = $this->zip->locateName( $source_filename );
		if ( $index === false ) {
			return;
		}

		// Get file stats.
		$stat = $this->zip->statIndex( $index );
		if ( $stat === false ) {
			return;
		}

		// Convert Unix permissions to octal.
		$perms = isset( $stat['mode'] ) ? ( (int) $stat['mode'] & 0777 ) : 0;

		// If the archive didn't carry usable Unix mode bits (0, or missing
		// the owner-read bit), fall back to a safe default rather than
		// locking the file out from everyone, including its owner.
		if ( 0 === $perms || 0 === ( $perms & 0400 ) ) {
			$perms = 0644;
		}

		// Apply permissions.
		if ( chmod( $destination_path, $perms ) ) {
			// Also apply modification time.
			if ( isset( $stat['mtime'] ) ) {
				touch( $destination_path, $stat['mtime'] );
			}
		}
	}

	/**
	 * Preserve directory permissions.
	 *
	 * Same safeguard as preserve_file_permissions() — never trust a zero or
	 * owner-unreadable mode from the archive's stat data.
	 *
	 * @param string $source_filename Source filename in archive.
	 * @param string $destination_path Destination directory path.
	 * @return void
	 */
	private function preserve_directory_permissions( $source_filename, $destination_path ) {
		// Get file index.
		$index = $this->zip->locateName( $source_filename );
		if ( $index === false ) {
			return;
		}

		// Get file stats.
		$stat = $this->zip->statIndex( $index );
		if ( $stat === false ) {
			return;
		}

		// Convert Unix permissions to octal.
		$perms = isset( $stat['mode'] ) ? ( (int) $stat['mode'] & 0777 ) : 0;

		// Directories need the owner execute bit too (to be traversable);
		// fall back to a safe default if the archive's mode is unusable.
		if ( 0 === $perms || 0 === ( $perms & 0500 ) ) {
			$perms = 0755;
		}

		// Apply permissions.
		if ( chmod( $destination_path, $perms ) ) {
			// Also apply modification time.
			if ( isset( $stat['mtime'] ) ) {
				touch( $destination_path, $stat['mtime'] );
			}
		}
	}

	/**
	 * Check if file is excluded.
	 *
	 * @param string $filename Filename.
	 * @param array  $exclude_patterns Exclude patterns.
	 * @return bool True if excluded.
	 */
	private function is_excluded( $filename, $exclude_patterns ) {
		foreach ( $exclude_patterns as $pattern ) {
			// Convert glob pattern to regex.
			$regex = $this->glob_to_regex( $pattern );
			if ( preg_match( $regex, $filename ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Convert glob pattern to regex.
	 *
	 * @param string $pattern Glob pattern.
	 * @return string Regex pattern.
	 */
	private function glob_to_regex( $pattern ) {
		$regex = str_replace(
			array( '*', '?', '.', '[', ']', '(', ')', '{', '}' ),
			array( '.*', '.', '\.', '\[', '\]', '\(', '\)', '\{', '\}' ),
			$pattern
		);

		return '/^' . $regex . '$/i';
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
	 * Get extraction statistics.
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
	 * Get archive contents.
	 *
	 * @param string $archive_path Archive path.
	 * @return array Archive contents.
	 */
	public function get_contents( $archive_path ) {
		$contents = array();

		$zip = new \ZipArchive();
		$result = $zip->open( $archive_path );

		if ( $result !== true ) {
			return $contents;
		}

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			$contents[] = array(
				'name' => $stat['name'],
				'size' => $stat['size'],
				'compressed_size' => $stat['comp_size'],
				'crc' => $stat['crc'],
				'method' => $stat['comp_method'],
				'time' => $stat['mtime'],
				'is_directory' => substr( $stat['name'], -1 ) === '/',
			);
		}

		$zip->close();

		return $contents;
	}

	/**
	 * Check if ZipArchive is available.
	 *
	 * @return bool True if available.
	 */
	public static function is_available() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Get archive path.
	 *
	 * @return string
	 */
	public function get_archive_path() {
		return $this->archive_path;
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
