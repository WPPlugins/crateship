<?php
/**
 * FileScannerService
 *
 * Scans directories and calculates file statistics.
 *
 * @package Crateship\Services\Utilities
 */

namespace Crateship\Services\Utilities;

use Crateship\Exceptions\StorageException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FileScannerService Class
 */
class FileScannerService {

	/**
	 * Default excluded directories.
	 *
	 * @var array
	 */
	private $default_excludes = array(
		'.git',
		'.svn',
		'.hg',
		'node_modules',
		'vendor',
		'.idea',
		'.vscode',
		'__MACOSX',
		'.DS_Store',
		'Thumbs.db',
	);

	/**
	 * Custom excluded directories.
	 *
	 * @var array
	 */
	private $custom_excludes = array();

	/**
	 * Scan results.
	 *
	 * @var array
	 */
	private $scan_results = array();

	/**
	 * Constructor.
	 *
	 * @param array $custom_excludes Custom directories to exclude.
	 */
	public function __construct( $custom_excludes = array() ) {
		$this->custom_excludes = $custom_excludes;
	}

	/**
	 * Scan directory recursively.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $options Scan options.
	 * @return array Scan results.
	 * @throws StorageException If directory cannot be scanned.
	 */
	public function scan( $directory, $options = array() ) {
		$defaults = array(
			'include_hidden' => false,
			'max_depth' => -1,
			'file_patterns' => array(),
			'exclude_patterns' => array(),
		);

		$options = wp_parse_args( $options, $defaults );

		// Validate directory.
		if ( ! file_exists( $directory ) ) {
			throw new StorageException(
				sprintf( 'Directory does not exist: %s', $directory ),
				5004
			);
		}

		if ( ! is_dir( $directory ) ) {
			throw new StorageException(
				sprintf( 'Path is not a directory: %s', $directory ),
				5004
			);
		}

		if ( ! is_readable( $directory ) ) {
			throw new StorageException(
				sprintf( 'Directory is not readable: %s', $directory ),
				5004
			);
		}

		// Reset scan results.
		$this->scan_results = array(
			'files' => array(),
			'directories' => array(),
			'total_files' => 0,
			'total_size' => 0,
			'scan_time' => 0,
		);

		$start_time = microtime( true );

		// Perform recursive scan.
		$this->recursive_scan( $directory, $directory, 0, $options );

		// Calculate scan time.
		$this->scan_results['scan_time'] = round( microtime( true ) - $start_time, 3 );

		return $this->scan_results;
	}

	/**
	 * Recursive directory scan.
	 *
	 * @param string $current_dir Current directory being scanned.
	 * @param string $base_dir Base directory for relative paths.
	 * @param int    $depth Current depth.
	 * @param array  $options Scan options.
	 * @return void
	 */
	private function recursive_scan( $current_dir, $base_dir, $depth, $options ) {
		// Check max depth.
		if ( $options['max_depth'] >= 0 && $depth > $options['max_depth'] ) {
			return;
		}

		try {
			$iterator = new \DirectoryIterator( $current_dir );

			foreach ( $iterator as $item ) {
				// Skip dots.
				if ( $item->isDot() ) {
					continue;
				}

				$name = $item->getFilename();
				$path = $item->getPathname();
				$relative_path = str_replace( $base_dir, '', $path );
				$relative_path = ltrim( $relative_path, '/\\' );

				// Skip excluded directories.
				if ( $item->isDir() && $this->is_excluded( $name ) ) {
					continue;
				}

				// Skip hidden files if not included.
				if ( ! $options['include_hidden'] && $this->is_hidden( $name ) ) {
					continue;
				}

				// Skip files matching exclude patterns.
				if ( ! empty( $options['exclude_patterns'] ) && $this->matches_patterns( $name, $options['exclude_patterns'] ) ) {
					continue;
				}

				if ( $item->isDir() ) {
					// Add directory to results.
					$this->scan_results['directories'][] = array(
						'path' => $relative_path,
						'absolute_path' => $path,
						'name' => $name,
						'depth' => $depth,
					);

					// Recurse into directory.
					$this->recursive_scan( $path, $base_dir, $depth + 1, $options );
				} elseif ( $item->isFile() ) {
					// Check file patterns if specified.
					if ( ! empty( $options['file_patterns'] ) && ! $this->matches_patterns( $name, $options['file_patterns'] ) ) {
						continue;
					}

					// Add file to results.
					$file_info = array(
						'path' => $relative_path,
						'absolute_path' => $path,
						'name' => $name,
						'size' => $item->getSize(),
						'modified' => $item->getMTime(),
						'extension' => $item->getExtension(),
						'depth' => $depth,
					);

					$this->scan_results['files'][] = $file_info;
					$this->scan_results['total_files']++;
					$this->scan_results['total_size'] += $file_info['size'];
				}
			}
		} catch ( \Exception $e ) {
			crateship_log_error( 'Error scanning directory: ' . $e->getMessage() );
		}
	}

	/**
	 * Check if directory/file is excluded.
	 *
	 * @param string $name Directory/file name.
	 * @return bool True if excluded.
	 */
	private function is_excluded( $name ) {
		$all_excludes = array_merge( $this->default_excludes, $this->custom_excludes );

		foreach ( $all_excludes as $exclude ) {
			if ( $name === $exclude ) {
				return true;
			}

			// Check if name starts with exclude pattern.
			if ( strpos( $name, $exclude ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if file is hidden.
	 *
	 * @param string $name File name.
	 * @return bool True if hidden.
	 */
	private function is_hidden( $name ) {
		return strpos( $name, '.' ) === 0;
	}

	/**
	 * Check if name matches patterns.
	 *
	 * @param string $name File/directory name.
	 * @param array  $patterns Patterns to match.
	 * @return bool True if matches.
	 */
	private function matches_patterns( $name, $patterns ) {
		foreach ( $patterns as $pattern ) {
			// Convert glob pattern to regex.
			$regex = $this->glob_to_regex( $pattern );
			if ( preg_match( $regex, $name ) ) {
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
	 * Get file count only.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $options Scan options.
	 * @return int File count.
	 */
	public function get_file_count( $directory, $options = array() ) {
		$results = $this->scan( $directory, $options );
		return $results['total_files'];
	}

	/**
	 * Get total size only.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $options Scan options.
	 * @return int Total size in bytes.
	 */
	public function get_total_size( $directory, $options = array() ) {
		$results = $this->scan( $directory, $options );
		return $results['total_size'];
	}

	/**
	 * Get files list only.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $options Scan options.
	 * @return array Files list.
	 */
	public function get_files_list( $directory, $options = array() ) {
		$results = $this->scan( $directory, $options );
		return $results['files'];
	}

	/**
	 * Get directories list only.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $options Scan options.
	 * @return array Directories list.
	 */
	public function get_directories_list( $directory, $options = array() ) {
		$results = $this->scan( $directory, $options );
		return $results['directories'];
	}

	/**
	 * Add custom exclude pattern.
	 *
	 * @param string $pattern Pattern to exclude.
	 * @return void
	 */
	public function add_exclude( $pattern ) {
		if ( ! in_array( $pattern, $this->custom_excludes, true ) ) {
			$this->custom_excludes[] = $pattern;
		}
	}

	/**
	 * Remove custom exclude pattern.
	 *
	 * @param string $pattern Pattern to remove.
	 * @return void
	 */
	public function remove_exclude( $pattern ) {
		$key = array_search( $pattern, $this->custom_excludes, true );
		if ( false !== $key ) {
			unset( $this->custom_excludes[ $key ] );
			$this->custom_excludes = array_values( $this->custom_excludes );
		}
	}

	/**
	 * Get custom excludes.
	 *
	 * @return array
	 */
	public function get_custom_excludes() {
		return $this->custom_excludes;
	}

	/**
	 * Set custom excludes.
	 *
	 * @param array $excludes Custom excludes.
	 * @return void
	 */
	public function set_custom_excludes( $excludes ) {
		$this->custom_excludes = $excludes;
	}

	/**
	 * Get default excludes.
	 *
	 * @return array
	 */
	public function get_default_excludes() {
		return $this->default_excludes;
	}

	/**
	 * Format size for display.
	 *
	 * @param int $bytes Size in bytes.
	 * @return string Formatted size.
	 */
	public function format_size( $bytes ) {
		return crateship_format_size( $bytes );
	}

	/**
	 * Get scan statistics summary.
	 *
	 * @param string $directory Directory to scan.
	 * @param array  $options Scan options.
	 * @return array Statistics summary.
	 */
	public function get_statistics( $directory, $options = array() ) {
		$results = $this->scan( $directory, $options );

		return array(
			'total_files' => $results['total_files'],
			'total_directories' => count( $results['directories'] ),
			'total_size' => $results['total_size'],
			'total_size_formatted' => $this->format_size( $results['total_size'] ),
			'scan_time' => $results['scan_time'],
			'average_file_size' => $results['total_files'] > 0 ? round( $results['total_size'] / $results['total_files'], 2 ) : 0,
		);
	}
}
