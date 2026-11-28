<?php
/**
 * BackupDirectoryService
 *
 * Manages backup directory operations.
 *
 * @package Crateship\Services\Recovery
 */

namespace Crateship\Services\Recovery;

use Crateship\Exceptions\StorageException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BackupDirectoryService Class
 */
class BackupDirectoryService {

	/**
	 * Backup directory path.
	 *
	 * @var string
	 */
	private $backup_dir;

	/**
	 * Temporary directory path.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->backup_dir = CRATESHIP_DATA_DIR . 'backups';
		$this->temp_dir = CRATESHIP_DATA_DIR . 'temp';
	}

	/**
	 * Create backup directory.
	 *
	 * @param string $subdirectory Optional subdirectory name.
	 * @return string Path to created directory.
	 * @throws StorageException If directory creation fails.
	 */
	public function create_backup_directory( $subdirectory = '' ) {
		$target_dir = $this->backup_dir;

		if ( ! empty( $subdirectory ) ) {
			$target_dir = $this->sanitize_path( $target_dir . '/' . $subdirectory );
		}

		// Verify parent directory permissions first.
		$parent_dir = dirname( $target_dir );
		if ( ! $this->verify_permissions( $parent_dir ) ) {
			throw new StorageException(
				sprintf(
					'Parent directory does not have write permissions: %s',
					$parent_dir
				),
				5001
			);
		}

		// Create directory if it doesn't exist.
		if ( ! file_exists( $target_dir ) ) {
			if ( ! wp_mkdir_p( $target_dir ) ) {
				throw new StorageException(
					sprintf(
						'Failed to create backup directory: %s',
						$target_dir
					),
					5001
				);
			}

			// Create index.php to prevent directory browsing.
			$this->create_index_file( $target_dir );

			// Create .htaccess to protect directory.
			$this->create_htaccess_file( $target_dir );
		}

		return $target_dir;
	}

	/**
	 * Verify directory permissions.
	 *
	 * @param string $directory Directory path.
	 * @return bool True if permissions are valid.
	 */
	public function verify_permissions( $directory ) {
		// Check if directory exists.
		if ( ! file_exists( $directory ) ) {
			// Try to create parent directories.
			$parent = dirname( $directory );
			if ( ! file_exists( $parent ) ) {
				return wp_mkdir_p( $parent );
			}
			return false;
		}

		// Check if directory is writable.
		if ( ! is_writable( $directory ) ) {
			return false;
		}

		// Check if directory is readable.
		if ( ! is_readable( $directory ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Cleanup temporary files.
	 *
	 * @param int $max_age Maximum age in seconds (default: 24 hours).
	 * @return int Number of files cleaned up.
	 */
	public function cleanup_temporary_files( $max_age = 86400 ) {
		if ( ! file_exists( $this->temp_dir ) ) {
			return 0;
		}

		$count = 0;
		$cutoff_time = time() - $max_age;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->temp_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$file_time = $file->getMTime();
					if ( $file_time < $cutoff_time ) {
						if ( unlink( $file->getPathname() ) ) {
							$count++;
						}
					}
				} elseif ( $file->isDir() ) {
					// Try to remove empty directories.
					@rmdir( $file->getPathname() );
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error cleaning temporary files: ' . $e->getMessage() );
		}

		return $count;
	}

	/**
	 * Delete expired backups.
	 *
	 * @param int $retention_days Number of days to retain backups.
	 * @return int Number of backups deleted.
	 */
	public function delete_expired_backups( $retention_days = 30 ) {
		if ( ! file_exists( $this->backup_dir ) ) {
			return 0;
		}

		$count = 0;
		$cutoff_time = time() - ( $retention_days * DAY_IN_SECONDS );

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->backup_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$file_time = $file->getMTime();
					if ( $file_time < $cutoff_time ) {
						if ( unlink( $file->getPathname() ) ) {
							$count++;
						}
					}
				} elseif ( $file->isDir() ) {
					// Try to remove empty directories.
					@rmdir( $file->getPathname() );
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error deleting expired backups: ' . $e->getMessage() );
		}

		return $count;
	}

	/**
	 * Get backup directory path.
	 *
	 * @return string
	 */
	public function get_backup_dir() {
		return $this->backup_dir;
	}

	/**
	 * Get temporary directory path.
	 *
	 * @return string
	 */
	public function get_temp_dir() {
		return $this->temp_dir;
	}

	/**
	 * Get backup directory size.
	 *
	 * @return int Size in bytes.
	 */
	public function get_backup_dir_size() {
		if ( ! file_exists( $this->backup_dir ) ) {
			return 0;
		}

		$size = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->backup_dir, \RecursiveDirectoryIterator::SKIP_DOTS )
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$size += $file->getSize();
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error calculating backup directory size: ' . $e->getMessage() );
		}

		return $size;
	}

	/**
	 * Get temporary directory size.
	 *
	 * @return int Size in bytes.
	 */
	public function get_temp_dir_size() {
		if ( ! file_exists( $this->temp_dir ) ) {
			return 0;
		}

		$size = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->temp_dir, \RecursiveDirectoryIterator::SKIP_DOTS )
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$size += $file->getSize();
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error calculating temp directory size: ' . $e->getMessage() );
		}

		return $size;
	}

	/**
	 * Count files in directory.
	 *
	 * @param string $directory Directory path.
	 * @return int Number of files.
	 */
	public function count_files( $directory ) {
		if ( ! file_exists( $directory ) ) {
			return 0;
		}

		$count = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS )
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$count++;
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error counting files: ' . $e->getMessage() );
		}

		return $count;
	}

	/**
	 * Check if directory is empty.
	 *
	 * @param string $directory Directory path.
	 * @return bool True if directory is empty.
	 */
	public function is_directory_empty( $directory ) {
		if ( ! file_exists( $directory ) ) {
			return true;
		}

		try {
			$iterator = new \FilesystemIterator( $directory, \FilesystemIterator::SKIP_DOTS );
			return ! $iterator->valid();
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error checking if directory is empty: ' . $e->getMessage() );
			return true;
		}
	}

	/**
	 * Sanitize file path.
	 *
	 * @param string $path File path.
	 * @return string Sanitized path.
	 */
	private function sanitize_path( $path ) {
		// Remove any directory traversal attempts.
		$path = str_replace( '..', '', $path );
		
		// Normalize slashes.
		$path = str_replace( '\\', '/', $path );
		
		// Remove duplicate slashes.
		$path = preg_replace( '/\/+/', '/', $path );
		
		// Remove trailing slash.
		$path = rtrim( $path, '/' );
		
		return $path;
	}

	/**
	 * Create index.php file to prevent directory browsing.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	private function create_index_file( $directory ) {
		$index_file = $directory . '/index.php';
		if ( ! file_exists( $index_file ) ) {
			file_put_contents( $index_file, '<?php' . PHP_EOL . '// Silence is golden.' );
		}
	}

	/**
	 * Create .htaccess file to protect directory.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	private function create_htaccess_file( $directory ) {
		$htaccess_file = $directory . '/.htaccess';
		if ( ! file_exists( $htaccess_file ) ) {
			$content = 'Deny from all' . PHP_EOL;
			file_put_contents( $htaccess_file, $content );
		}
	}

	/**
	 * Ensure backup directory exists and is writable.
	 *
	 * @return bool True if directory is ready.
	 */
	public function ensure_backup_directory() {
		try {
			$this->create_backup_directory();
			return true;
		} catch ( StorageException $e ) {
			crateship_log_error( $e->getMessage() );
			return false;
		}
	}

	/**
	 * Ensure temp directory exists and is writable.
	 *
	 * @return bool True if directory is ready.
	 */
	public function ensure_temp_directory() {
		if ( ! file_exists( $this->temp_dir ) ) {
			if ( ! wp_mkdir_p( $this->temp_dir ) ) {
				crateship_log_error( 'Failed to create temp directory: ' . $this->temp_dir );
				return false;
			}

			// Create index.php to prevent directory browsing.
			$this->create_index_file( $this->temp_dir );

			// Create .htaccess to protect directory.
			$this->create_htaccess_file( $this->temp_dir );
		}

		if ( ! $this->verify_permissions( $this->temp_dir ) ) {
			crateship_log_error( 'Temp directory is not writable: ' . $this->temp_dir );
			return false;
		}

		return true;
	}
}
