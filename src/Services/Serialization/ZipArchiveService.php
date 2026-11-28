<?php
/**
 * ZipArchiveService
 *
 * Creates ZIP archives with chunk writing and progress reporting.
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
 * ZipArchiveService Class
 */
class ZipArchiveService {

	/**
	 * ZipArchive instance.
	 *
	 * @var \ZipArchive
	 */
	private $zip;

	/**
	 * Archive file path.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Chunk size for writing.
	 *
	 * @var int
	 */
	private $chunk_size = 1048576; // 1MB default.

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Archive statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Compression level (0-9).
	 *
	 * @var int
	 */
	private $compression_level = 6;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->zip = new \ZipArchive();
	}

	/**
	 * Set chunk size.
	 *
	 * @param int $size Chunk size in bytes.
	 * @return void
	 */
	public function set_chunk_size( $size ) {
		$this->chunk_size = max( 65536, intval( $size ) ); // Minimum 64KB.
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
	 * Set compression level.
	 *
	 * @param int $level Compression level (0-9).
	 * @return void
	 */
	public function set_compression_level( $level ) {
		$this->compression_level = max( 0, min( 9, intval( $level ) ) );
	}

	/**
	 * Create archive.
	 *
	 * @param string $archive_path Path to create archive.
	 * @param array  $options Archive options.
	 * @return array Archive creation results.
	 * @throws StorageException If archive creation fails.
	 */
	public function create_archive( $archive_path, $options = array() ) {
		$defaults = array(
			'files' => array(),
			'directories' => array(),
			'chunk_size' => 1048576,
			'compression_level' => 6,
			'comment' => '',
		);

		$options = wp_parse_args( $options, $defaults );

		// Override with class settings.
		if ( $this->chunk_size > 0 ) {
			$options['chunk_size'] = $this->chunk_size;
		}
		if ( $this->compression_level >= 0 ) {
			$options['compression_level'] = $this->compression_level;
		}

		$this->archive_path = $archive_path;

		// Initialize statistics.
		$this->stats = array(
			'total_files' => 0,
			'added_files' => 0,
			'total_size' => 0,
			'compressed_size' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		// Open archive.
		$flags = \ZipArchive::CREATE | \ZipArchive::OVERWRITE;
		if ( $this->zip->open( $archive_path, $flags ) !== true ) {
			throw new StorageException(
				sprintf( 'Failed to create archive: %s', $archive_path ),
				5002
			);
		}

		// Set compression method.
		if ( method_exists( $this->zip, 'setCompressionIndex' ) ) {
			$this->zip->setCompressionIndex( 0, \ZipArchive::CM_DEFLATE );
		}

		// Add comment if provided.
		if ( ! empty( $options['comment'] ) ) {
			$this->zip->setArchiveComment( $options['comment'] );
		}

		// Add files.
		if ( ! empty( $options['files'] ) ) {
			foreach ( $options['files'] as $file ) {
				$this->add_file( $file, $options );
			}
		}

		// Add directories.
		if ( ! empty( $options['directories'] ) ) {
			foreach ( $options['directories'] as $directory ) {
				$this->add_directory( $directory, $options );
			}
		}

		// Close archive.
		if ( $this->zip->close() !== true ) {
			throw new StorageException(
				sprintf( 'Failed to close archive: %s', $archive_path ),
				5002
			);
		}

		// Finalize statistics.
		$this->stats['end_time'] = microtime( true );
		$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

		// Get final archive size.
		if ( file_exists( $archive_path ) ) {
			$this->stats['compressed_size'] = filesize( $archive_path );
		}

		return array(
			'success' => true,
			'archive_path' => $archive_path,
			'statistics' => $this->stats,
		);
	}

	/**
	 * Add file to archive.
	 *
	 * @param string $file_path File path.
	 * @param array  $options Archive options.
	 * @return void
	 */
	private function add_file( $file_path, $options ) {
		if ( ! file_exists( $file_path ) ) {
			crateship_log_error( sprintf( 'File does not exist: %s', $file_path ) );
			return;
		}

		if ( ! is_file( $file_path ) ) {
			crateship_log_error( sprintf( 'Path is not a file: %s', $file_path ) );
			return;
		}

		if ( ! is_readable( $file_path ) ) {
			crateship_log_error( sprintf( 'File is not readable: %s', $file_path ) );
			return;
		}

		$file_size = filesize( $file_path );
		$this->stats['total_size'] += $file_size;
		$this->stats['total_files']++;

		// Determine archive path.
		$archive_name = basename( $file_path );

		// Add file with chunked reading for large files.
		if ( $file_size > $options['chunk_size'] ) {
			$this->add_file_chunked( $file_path, $archive_name, $options );
		} else {
			// Add file directly for small files.
			$this->add_file_direct( $file_path, $archive_name, $options );
		}

		$this->stats['added_files']++;

		// Trigger progress callback.
		$this->trigger_progress( 'file_added', array(
			'file' => $file_path,
			'size' => $file_size,
			'archive_name' => $archive_name,
		) );
	}

	/**
	 * Add file directly (for small files).
	 *
	 * @param string $file_path File path.
	 * @param string $archive_name Name in archive.
	 * @param array  $options Archive options.
	 * @return void
	 */
	private function add_file_direct( $file_path, $archive_name, $options ) {
		$result = $this->zip->addFile( $file_path, $archive_name );

		if ( ! $result ) {
			throw new StorageException(
				sprintf( 'Failed to add file to archive: %s', $file_path ),
				5002
			);
		}

		// Set compression level if supported.
		if ( method_exists( $this->zip, 'setCompressionIndex' ) ) {
			$index = $this->zip->locateName( $archive_name );
			if ( $index !== false ) {
				$this->zip->setCompressionIndex( $index, \ZipArchive::CM_DEFLATE, $options['compression_level'] );
			}
		}
	}

	/**
	 * Add file with chunked reading (for large files).
	 *
	 * @param string $file_path File path.
	 * @param string $archive_name Name in archive.
	 * @param array  $options Archive options.
	 * @return void
	 */
	private function add_file_chunked( $file_path, $archive_name, $options ) {
		$handle = fopen( $file_path, 'rb' );
		if ( ! $handle ) {
			throw new StorageException(
				sprintf( 'Failed to open file for reading: %s', $file_path ),
				5003
			);
		}

		// Add file to archive first.
		$this->zip->addFile( $file_path, $archive_name );

		// Set compression level if supported.
		if ( method_exists( $this->zip, 'setCompressionIndex' ) ) {
			$index = $this->zip->locateName( $archive_name );
			if ( $index !== false ) {
				$this->zip->setCompressionIndex( $index, \ZipArchive::CM_DEFLATE, $options['compression_level'] );
			}
		}

		// Read in chunks and report progress.
		$total_read = 0;
		$file_size = filesize( $file_path );

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, $options['chunk_size'] );
			$total_read += strlen( $chunk );

			// Trigger progress callback for each chunk.
			$this->trigger_progress( 'chunk_read', array(
				'file' => $file_path,
				'chunk_size' => strlen( $chunk ),
				'total_read' => $total_read,
				'file_size' => $file_size,
				'progress' => ( $total_read / $file_size ) * 100,
			) );
		}

		fclose( $handle );
	}

	/**
	 * Add directory to archive.
	 *
	 * @param string $directory_path Directory path.
	 * @param array  $options Archive options.
	 * @return void
	 */
	private function add_directory( $directory_path, $options ) {
		if ( ! file_exists( $directory_path ) ) {
			crateship_log_error( sprintf( 'Directory does not exist: %s', $directory_path ) );
			return;
		}

		if ( ! is_dir( $directory_path ) ) {
			crateship_log_error( sprintf( 'Path is not a directory: %s', $directory_path ) );
			return;
		}

		if ( ! is_readable( $directory_path ) ) {
			crateship_log_error( sprintf( 'Directory is not readable: %s', $directory_path ) );
			return;
		}

		// Add directory and its contents recursively.
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $directory_path, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			$base_path = dirname( $directory_path );

			foreach ( $iterator as $item ) {
				$item_path = $item->getPathname();
				$relative_path = str_replace( $base_path . '/', '', $item_path );
				$relative_path = ltrim( $relative_path, '/\\' );

				if ( $item->isDir() ) {
					// Add directory to archive.
					$this->zip->addEmptyDir( $relative_path );
				} elseif ( $item->isFile() ) {
					// Add file to archive.
					$this->add_file( $item_path, $options );
				}
			}
		} catch ( \Exception $e ) {
			throw new StorageException(
				sprintf( 'Error adding directory to archive: %s - %s', $directory_path, $e->getMessage() ),
				5002
			);
		}
	}

	/**
	 * Add string content to archive.
	 *
	 * @param string $content Content to add.
	 * @param string $name Name in archive.
	 * @return void
	 */
	public function add_string( $content, $name ) {
		$result = $this->zip->addFromString( $name, $content );

		if ( ! $result ) {
			throw new StorageException(
				sprintf( 'Failed to add string to archive: %s', $name ),
				5002
			);
		}

		$this->stats['total_files']++;
		$this->stats['added_files']++;
		$this->stats['total_size'] += strlen( $content );

		// Trigger progress callback.
		$this->trigger_progress( 'string_added', array(
			'name' => $name,
			'size' => strlen( $content ),
		) );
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
	 * Get archive statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Get archive file count.
	 *
	 * @param string $archive_path Archive path.
	 * @return int File count.
	 */
	public function get_file_count( $archive_path ) {
		$zip = new \ZipArchive();
		if ( $zip->open( $archive_path ) !== true ) {
			return 0;
		}

		$count = $zip->numFiles;
		$zip->close();

		return $count;
	}

	/**
	 * Get archive size.
	 *
	 * @param string $archive_path Archive path.
	 * @return int Size in bytes.
	 */
	public function get_archive_size( $archive_path ) {
		if ( ! file_exists( $archive_path ) ) {
			return 0;
		}

		return filesize( $archive_path );
	}

	/**
	 * Validate archive.
	 *
	 * @param string $archive_path Archive path.
	 * @return bool True if valid.
	 */
	public function validate_archive( $archive_path ) {
		if ( ! file_exists( $archive_path ) ) {
			return false;
		}

		$zip = new \ZipArchive();
		$result = $zip->open( $archive_path );
		$zip->close();

		return $result === true;
	}

	/**
	 * List archive contents.
	 *
	 * @param string $archive_path Archive path.
	 * @return array Archive contents.
	 */
	public function list_contents( $archive_path ) {
		$contents = array();

		$zip = new \ZipArchive();
		if ( $zip->open( $archive_path ) !== true ) {
			return $contents;
		}

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$contents[] = $zip->getNameIndex( $i );
		}

		$zip->close();

		return $contents;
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
}
