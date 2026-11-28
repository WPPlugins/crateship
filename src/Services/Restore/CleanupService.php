<?php
/**
 * CleanupService
 *
 * Cleans up temporary files and expired data.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CleanupService Class
 */
class CleanupService {

	/**
	 * Temporary directory.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * Upload directory.
	 *
	 * @var string
	 */
	private $upload_dir;

	/**
	 * Log directory.
	 *
	 * @var string
	 */
	private $log_dir;

	/**
	 * Backup directory.
	 *
	 * @var string
	 */
	private $backup_dir;

	/**
	 * Log retention period in days.
	 *
	 * @var int
	 */
	private $log_retention_days = 30;

	/**
	 * Upload expiration period in hours.
	 *
	 * @var int
	 */
	private $upload_expiration_hours = 24;

	/**
	 * Cleanup statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->temp_dir = CRATESHIP_DATA_DIR . 'temp';
		$this->upload_dir = $this->temp_dir . '/uploads';
		$this->log_dir = CRATESHIP_DATA_DIR . 'logs';
		$this->backup_dir = CRATESHIP_DATA_DIR . 'backups';
	}

	/**
	 * Set temporary directory.
	 *
	 * @param string $dir Temporary directory path.
	 * @return void
	 */
	public function set_temp_dir( $dir ) {
		$this->temp_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set upload directory.
	 *
	 * @param string $dir Upload directory path.
	 * @return void
	 */
	public function set_upload_dir( $dir ) {
		$this->upload_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set log directory.
	 *
	 * @param string $dir Log directory path.
	 * @return void
	 */
	public function set_log_dir( $dir ) {
		$this->log_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set backup directory.
	 *
	 * @param string $dir Backup directory path.
	 * @return void
	 */
	public function set_backup_dir( $dir ) {
		$this->backup_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set log retention period.
	 *
	 * @param int $days Retention period in days.
	 * @return void
	 */
	public function set_log_retention_days( $days ) {
		$this->log_retention_days = max( 1, intval( $days ) );
	}

	/**
	 * Set upload expiration period.
	 *
	 * @param int $hours Expiration period in hours.
	 * @return void
	 */
	public function set_upload_expiration_hours( $hours ) {
		$this->upload_expiration_hours = max( 1, intval( $hours ) );
	}

	/**
	 * Run all cleanup tasks.
	 *
	 * @param array $options Cleanup options.
	 * @return array Cleanup results.
	 */
	public function cleanup( $options = array() ) {
		$defaults = array(
			'cleanup_temp_files' => true,
			'cleanup_expired_uploads' => true,
			'cleanup_orphaned_dirs' => true,
			'cleanup_old_logs' => true,
		);

		$options = wp_parse_args( $options, $defaults );

		// Initialize statistics.
		$this->stats = array(
			'temp_files_removed' => 0,
			'expired_uploads_removed' => 0,
			'orphaned_dirs_removed' => 0,
			'old_logs_removed' => 0,
			'bytes_freed' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		try {
			// Cleanup temporary files.
			if ( $options['cleanup_temp_files'] ) {
				$this->cleanup_temp_files();
			}

			// Cleanup expired uploads.
			if ( $options['cleanup_expired_uploads'] ) {
				$this->cleanup_expired_uploads();
			}

			// Cleanup orphaned directories.
			if ( $options['cleanup_orphaned_dirs'] ) {
				$this->cleanup_orphaned_dirs();
			}

			// Cleanup old logs.
			if ( $options['cleanup_old_logs'] ) {
				$this->cleanup_old_logs();
			}

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

			return array(
				'success' => true,
				'statistics' => $this->stats,
			);

		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'error' => $e->getMessage(),
				'statistics' => $this->stats,
			);
		}
	}

	/**
	 * Cleanup temporary files.
	 *
	 * @return void
	 */
	private function cleanup_temp_files() {
		$temp_subdirs = array(
			'extracted',
			'chunks',
			'backups',
		);

		foreach ( $temp_subdirs as $subdir ) {
			$path = $this->temp_dir . '/' . $subdir;

			if ( ! is_dir( $path ) ) {
				continue;
			}

			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					$size = $item->getSize();
					if ( unlink( $item->getPathname() ) ) {
						$this->stats['temp_files_removed']++;
						$this->stats['bytes_freed'] += $size;
					}
				}
			}

			// Remove empty directories.
			$this->remove_empty_directories( $path );
		}
	}

	/**
	 * Cleanup expired uploads.
	 *
	 * @return void
	 */
	private function cleanup_expired_uploads() {
		if ( ! is_dir( $this->upload_dir ) ) {
			return;
		}

		$expiration_time = time() - ( $this->upload_expiration_hours * 3600 );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->upload_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isFile() ) {
				$mtime = $item->getMTime();

				if ( $mtime < $expiration_time ) {
					$size = $item->getSize();
					if ( unlink( $item->getPathname() ) ) {
						$this->stats['expired_uploads_removed']++;
						$this->stats['bytes_freed'] += $size;
					}
				}
			}
		}

		// Remove empty directories.
		$this->remove_empty_directories( $this->upload_dir );
	}

	/**
	 * Cleanup orphaned directories.
	 *
	 * @return void
	 */
	private function cleanup_orphaned_dirs() {
		// Check temp directory for orphaned directories.
		if ( ! is_dir( $this->temp_dir ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temp_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// Check if directory is empty.
				if ( $this->is_directory_empty( $item->getPathname() ) ) {
					if ( rmdir( $item->getPathname() ) ) {
						$this->stats['orphaned_dirs_removed']++;
					}
				}
			}
		}
	}

	/**
	 * Cleanup old logs.
	 *
	 * @return void
	 */
	private function cleanup_old_logs() {
		if ( ! is_dir( $this->log_dir ) ) {
			return;
		}

		$retention_time = time() - ( $this->log_retention_days * 86400 );

		$files = glob( $this->log_dir . '/*.log' );

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				$mtime = filemtime( $file );

				if ( $mtime < $retention_time ) {
					$size = filesize( $file );
					if ( unlink( $file ) ) {
						$this->stats['old_logs_removed']++;
						$this->stats['bytes_freed'] += $size;
					}
				}
			}
		}
	}

	/**
	 * Remove empty directories recursively.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	private function remove_empty_directories( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				if ( $this->is_directory_empty( $item->getPathname() ) ) {
					rmdir( $item->getPathname() );
				}
			}
		}

		// Check if parent directory is now empty.
		if ( $this->is_directory_empty( $directory ) ) {
			rmdir( $directory );
		}
	}

	/**
	 * Check if directory is empty.
	 *
	 * @param string $directory Directory path.
	 * @return bool True if empty.
	 */
	private function is_directory_empty( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return true;
		}

		$iterator = new \FilesystemIterator( $directory, \FilesystemIterator::SKIP_DOTS );

		return iterator_count( $iterator ) === 0;
	}

	/**
	 * Get statistics.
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
	 * Get temp directory.
	 *
	 * @return string Temp directory.
	 */
	public function get_temp_dir() {
		return $this->temp_dir;
	}

	/**
	 * Get upload directory.
	 *
	 * @return string Upload directory.
	 */
	public function get_upload_dir() {
		return $this->upload_dir;
	}

	/**
	 * Get log directory.
	 *
	 * @return string Log directory.
	 */
	public function get_log_dir() {
		return $this->log_dir;
	}

	/**
	 * Get backup directory.
	 *
	 * @return string Backup directory.
	 */
	public function get_backup_dir() {
		return $this->backup_dir;
	}

	/**
	 * Get directory size.
	 *
	 * @param string $directory Directory path.
	 * @return int Size in bytes.
	 */
	public function get_directory_size( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return 0;
		}

		$size = 0;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isFile() ) {
				$size += $item->getSize();
			}
		}

		return $size;
	}

	/**
	 * Get file count in directory.
	 *
	 * @param string $directory Directory path.
	 * @return int File count.
	 */
	public function get_file_count( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return 0;
		}

		$count = 0;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isFile() ) {
				$count++;
			}
		}

		return $count;
	}
}
