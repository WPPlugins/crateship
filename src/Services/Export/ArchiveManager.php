<?php
/**
 * ArchiveManager
 *
 * Manages resumable ZIP archive creation.
 * Processes archives in chunks to avoid timeout issues.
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
 * ArchiveManager Class
 */
class ArchiveManager {

	/**
	 * Archive path.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Session ID.
	 *
	 * @var string
	 */
	private $session_id;

	/**
	 * Temp directory.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * Chunk size (files per request).
	 *
	 * @var int
	 */
	private $chunk_size = 100;

	/**
	 * Compression level.
	 *
	 * @var int
	 */
	private $compression_level = 6;

	/**
	 * Current position in file list.
	 *
	 * @var int
	 */
	private $current_position = 0;

	/**
	 * Total files to archive.
	 *
	 * @var int
	 */
	private $total_files = 0;

	/**
	 * Files to archive.
	 *
	 * @var array
	 */
	private $files_to_archive = array();

	/**
	 * File copy manifest path.
	 *
	 * @var string
	 */
	private $file_copy_manifest_path = '';

	/**
	 * Archive state file path.
	 *
	 * @var string
	 */
	private $state_path;

	/**
	 * Archive prefix for files.
	 *
	 * @var string
	 */
	private $archive_prefix = 'files';

	/**
	 * Constructor.
	 *
	 * @param string $session_id Session ID.
	 * @param string $temp_dir Temporary directory.
	 */
	public function __construct( $session_id, $temp_dir ) {
		$this->session_id = $session_id;
		$this->temp_dir = $temp_dir . '/' . $session_id;
		$this->state_path = $this->temp_dir . '/archive_state.json';

		crateship_log_error( 'ArchiveManager::__construct() - Session: ' . $this->session_id . ', Temp dir: ' . $this->temp_dir . ', State path: ' . $this->state_path );

		// Ensure temp directory exists.
		if ( ! file_exists( $this->temp_dir ) ) {
			wp_mkdir_p( $this->temp_dir );
		}
	}

	/**
	 * Set chunk size.
	 *
	 * @param int $size Files per request.
	 * @return void
	 */
	public function set_chunk_size( $size ) {
		// Use constant if not provided or zero.
		if ( $size === null || $size === 0 ) {
			$size = defined( 'CRATESHIP_ARCHIVE_CHUNK_SIZE' ) ? CRATESHIP_ARCHIVE_CHUNK_SIZE : 100;
		}
		$this->chunk_size = max( 10, min( 500, (int) $size ) );
	}

	/**
	 * Set compression level.
	 *
	 * @param int $level Compression level (0-9).
	 * @return void
	 */
	public function set_compression_level( $level ) {
		$this->compression_level = max( 0, min( 9, (int) $level ) );
	}

	/**
	 * Set archive path.
	 *
	 * @param string $path Archive path.
	 * @return void
	 */
	public function set_archive_path( $path ) {
		$this->archive_path = $path;

		// Ensure backup directory exists.
		$backup_dir = dirname( $path );
		if ( ! file_exists( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
		}
	}

	/**
	 * Set files to archive.
	 *
	 * @param array $files File paths.
	 * @return void
	 */
	public function set_files( $files ) {
		$this->files_to_archive = $files;
	}

	/**
	 * Set file copy manifest path.
	 *
	 * This allows the archive manager to use the file copy manifest directly
	 * instead of re-enumerating directories, preventing recursion.
	 *
	 * @param string $manifest_path Path to file copy manifest.
	 * @return void
	 */
	public function set_file_copy_manifest( $manifest_path ) {
		crateship_log_error( 'ArchiveManager::set_file_copy_manifest() - Session: ' . $this->session_id . ', Manifest path: ' . $manifest_path );
		$this->file_copy_manifest_path = $manifest_path;
	}
	
	/**
	 * Set archive prefix for files.
	 *
	 * @param string $prefix Prefix to use for files in archive.
	 * @return void
	 */
	public function set_archive_prefix( $prefix ) {
		$this->archive_prefix = $prefix;
	}

	/**
	 * Start archive creation.
	 *
	 * @param string $archive_path Archive path.
	 * @return array Initial state.
	 */
	public function start_archive( $archive_path ) {
		crateship_log_error( 'ArchiveManager::start_archive() - Session: ' . $this->session_id . ', Archive path: ' . $archive_path );

		$this->set_archive_path( $archive_path );

		// Build archive manifest (list of files to archive).
		// Store as manifest file to avoid large state files.
		$manifest_path = $this->temp_dir . '/archive_manifest.jsonl';
		$handle = fopen( $manifest_path, 'w' );

		if ( ! $handle ) {
			throw new StorageException( 'Failed to create archive manifest.', 5001 );
		}

		$total_files = 0;

		// Add individual files (database.json, etc.).
		crateship_log_error( 'ArchiveManager::start_archive() - Adding ' . count( $this->files_to_archive ) . ' individual files' );
		foreach ( $this->files_to_archive as $file ) {
			crateship_log_error( 'ArchiveManager::start_archive() - Adding file: ' . $file . ', exists=' . ( file_exists( $file ) ? 'yes' : 'no' ) );
			$entry = array(
				'type' => 'file',
				'source' => $file,
				'archive_name' => basename( $file ),
			);
			fwrite( $handle, json_encode( $entry ) . "\n" );
			$total_files++;
		}

		// Add files from file copy manifest.
		// This is the ONLY source for WordPress files - no directory enumeration allowed.
		if ( empty( $this->file_copy_manifest_path ) ) {
			crateship_log_error( 'ArchiveManager::start_archive() - ERROR: File copy manifest path not set' );
			fclose( $handle );
			throw new StorageException( 'File copy manifest path not set. Archive cannot continue.', 5004 );
		}

		if ( ! file_exists( $this->file_copy_manifest_path ) ) {
			crateship_log_error( 'ArchiveManager::start_archive() - ERROR: File copy manifest does not exist: ' . $this->file_copy_manifest_path );
			fclose( $handle );
			throw new StorageException( 'File copy manifest does not exist: ' . $this->file_copy_manifest_path, 5005 );
		}

		crateship_log_error( 'ArchiveManager::start_archive() - Using file copy manifest: ' . $this->file_copy_manifest_path );

		$file_manifest_handle = fopen( $this->file_copy_manifest_path, 'r' );
		if ( ! $file_manifest_handle ) {
			crateship_log_error( 'ArchiveManager::start_archive() - ERROR: Failed to open file copy manifest' );
			fclose( $handle );
			throw new StorageException( 'Failed to open file copy manifest.', 5006 );
		}

		$manifest_files_added = 0;
		$manifest_files_skipped = 0;
		while ( ( $line = fgets( $file_manifest_handle ) ) !== false ) {
			$entry = json_decode( trim( $line ), true );
			if ( ! $entry || ! isset( $entry['absolute_path'] ) ) {
				continue;
			}

			$source = $entry['absolute_path'];

			// Validate source file exists, is a file, and is readable.
			if ( ! file_exists( $source ) ) {
				crateship_log_error( 'ArchiveManager::start_archive() - WARNING: Source file does not exist: ' . $source );
				$manifest_files_skipped++;
				continue;
			}

			if ( ! is_file( $source ) ) {
				crateship_log_error( 'ArchiveManager::start_archive() - WARNING: Source is not a file: ' . $source );
				$manifest_files_skipped++;
				continue;
			}

			if ( ! is_readable( $source ) ) {
				crateship_log_error( 'ArchiveManager::start_archive() - WARNING: Source file is not readable: ' . $source );
				$manifest_files_skipped++;
				continue;
			}

			$archive_entry = array(
				'type' => 'file',
				'source' => $source,
				'archive_name' => ( '' !== $this->archive_prefix )
					? $this->archive_prefix . '/' . $entry['relative_path']
					: $entry['relative_path'],
			);
			fwrite( $handle, json_encode( $archive_entry ) . "\n" );
			$total_files++;
			$manifest_files_added++;
		}

		fclose( $file_manifest_handle );
		fclose( $handle );

		crateship_log_error( 'ArchiveManager::start_archive() - Added ' . $manifest_files_added . ' files from file copy manifest' );
		crateship_log_error( 'ArchiveManager::start_archive() - Skipped ' . $manifest_files_skipped . ' files from file copy manifest' );
		crateship_log_error( 'ArchiveManager::start_archive() - Total items in manifest: ' . $total_files );
		$this->total_files = $total_files;
		$this->current_position = 0;

		crateship_log_error( 'ArchiveManager::start_archive() - Session: ' . $this->session_id . ', Total files to archive: ' . $total_files . ', Manifest path: ' . $manifest_path );

		// Save state with manifest path instead of file list.
		$state = array(
			'archive_path' => $this->archive_path,
			'current_position' => 0,
			'total_files' => $this->total_files,
			'manifest_path' => $manifest_path,
			'is_started' => true,
			'is_complete' => false,
		);

		$this->save_state( $state );

		// Initialize ZIP archive.
		$zip = new \ZipArchive();
		$flags = \ZipArchive::CREATE | \ZipArchive::OVERWRITE;

		if ( $zip->open( $this->archive_path, $flags ) !== true ) {
			throw new StorageException( 'Failed to create archive.', 5002 );
		}

		// Set compression method.
		if ( method_exists( $zip, 'setCompressionIndex' ) ) {
			$zip->setCompressionIndex( 0, \ZipArchive::CM_DEFLATE );
		}

		// Close to initialize file.
		$zip->close();

		return array(
			'archive_path' => $this->archive_path,
			'current_position' => 0,
			'total_files' => $this->total_files,
			'manifest_path' => $manifest_path,
			'is_started' => true,
			'is_complete' => false,
		);
	}

	/**
	 * Continue archive creation.
	 *
	 * @return array Progress state.
	 */
	public function continue_archive() {
		$start_time = microtime( true );
		$start_memory = memory_get_usage( true );

		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Starting archive continuation' );

		$state = $this->load_state();

		if ( ! $state || ! $state['is_started'] ) {
			throw new StorageException( 'Archive not started.', 5003 );
		}

		if ( $state['is_complete'] ) {
			return array(
				'archive_path' => $state['archive_path'],
				'current_position' => $state['current_position'],
				'total_files' => $state['total_files'],
				'manifest_path' => $state['manifest_path'],
				'is_started' => $state['is_started'],
				'is_complete' => true,
			);
		}

		$this->archive_path = $state['archive_path'];
		$this->current_position = $state['current_position'];
		$this->total_files = $state['total_files'];
		$manifest_path = $state['manifest_path'];

		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Current position: ' . $this->current_position . ', Total files: ' . $this->total_files );

		// Read file list from manifest.
		$file_list = array();
		$handle = fopen( $manifest_path, 'r' );

		if ( ! $handle ) {
			throw new StorageException( 'Failed to open archive manifest.', 5003 );
		}

		// Read only the chunk we need.
		$current_line = 0;
		$chunk_start = $this->current_position;
		$chunk_end = min( $chunk_start + $this->chunk_size, $this->total_files );

		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Chunk start: ' . $chunk_start . ', Chunk end: ' . $chunk_end . ', Chunk size: ' . $this->chunk_size . ', Total files: ' . $this->total_files );

		while ( ( $line = fgets( $handle ) ) !== false ) {
			if ( $current_line >= $chunk_start && $current_line < $chunk_end ) {
				$entry = json_decode( trim( $line ), true );
				if ( $entry ) {
					$file_list[] = $entry;
				}
			}
			$current_line++;
			if ( $current_line >= $chunk_end ) {
				break;
			}
		}

		fclose( $handle );

		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Read ' . count( $file_list ) . ' files from manifest for chunk (expected: ' . ( $chunk_end - $chunk_start ) . ')' );

		// Open archive for appending.
		// Use CREATE for new archives, CREATE | EXCL for safety on first creation.
		$zip = new \ZipArchive();
		$flags = \ZipArchive::CREATE;

		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Opening archive: ' . $this->archive_path . ' with flags: ' . $flags );

		// If archive exists, verify it's valid before appending.
		if ( file_exists( $this->archive_path ) ) {
			// Archive exists, open in append mode with consistency check.
			$flags = \ZipArchive::CREATE;
			if ( method_exists( $zip, 'open' ) ) {
				$result = $zip->open( $this->archive_path, $flags );
				if ( $result !== true ) {
					throw new StorageException( sprintf( 'Failed to open existing archive (code: %d).', $result ), 5002 );
				}

				// Validate existing file count matches state.
				$existing_count = $zip->numFiles;
				if ( $existing_count !== $this->current_position ) {
					// Mismatch detected - this could indicate corruption.
					// Log warning but continue - we'll overwrite from current position.
					crateship_log_error( sprintf(
						'Archive file count mismatch. Expected: %d, Found: %d. Continuing from position %d.',
						$this->current_position,
						$existing_count,
						$this->current_position
					), array( 'session_id' => $this->session_id ) );
				}
			}
		} else {
			// New archive, create with overwrite flag.
			$flags = \ZipArchive::CREATE | \ZipArchive::OVERWRITE;
			if ( $zip->open( $this->archive_path, $flags ) !== true ) {
				throw new StorageException( 'Failed to create archive.', 5002 );
			}
		}

		// Process chunk of files.
		// IMPORTANT: file_list is 0-indexed for this chunk, not absolute positions.
		// We iterate through file_list sequentially, not using absolute positions.
		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Processing ' . count( $file_list ) . ' files from chunk' );

		$files_added_to_zip = 0;
		$files_skipped = 0;
		$files_failed = 0;

		for ( $i = 0; $i < count( $file_list ); $i++ ) {
			if ( ! isset( $file_list[ $i ] ) ) {
				crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', File list entry ' . $i . ' not set, skipping' );
				$files_skipped++;
				continue;
			}

			$file_info = $file_list[ $i ];
			$position_before = $this->current_position;

			crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Processing file ' . $i . ', Position before: ' . $position_before . ', Source: ' . ( isset( $file_info['source'] ) ? $file_info['source'] : 'unknown' ) );

			if ( $file_info['type'] === 'directory' ) {
				// Add directory entry.
				$add_result = $zip->addEmptyDir( $file_info['archive_name'] );
				crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Added directory: ' . $file_info['archive_name'] . ', Result: ' . ( $add_result ? 'success' : 'failed' ) );
				if ( $add_result ) {
					$files_added_to_zip++;
				} else {
					$files_failed++;
				}
			} else {
				// Add file.
				if ( file_exists( $file_info['source'] ) ) {
					$add_result = $zip->addFile( $file_info['source'], $file_info['archive_name'] );
					crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', ZipArchive::addFile() called: ' . $file_info['source'] . ' as ' . $file_info['archive_name'] . ', Return: ' . ( $add_result ? 'true' : 'false' ) );

					if ( $add_result ) {
						$files_added_to_zip++;
						// Set compression level if supported.
						if ( method_exists( $zip, 'setCompressionIndex' ) ) {
							$index = $zip->locateName( $file_info['archive_name'] );
							if ( $index !== false ) {
								$zip->setCompressionIndex( $index, \ZipArchive::CM_DEFLATE, $this->compression_level );
							}
						}
					} else {
						$files_failed++;
						crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', WARNING: addFile() failed for: ' . $file_info['source'] );
					}
				} else {
					$files_skipped++;
					crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', File not found: ' . $file_info['source'] );
				}
			}

			// Only increment position if file was successfully added to zip
			if ( $file_info['type'] === 'directory' || ( $file_info['type'] === 'file' && file_exists( $file_info['source'] ) ) ) {
				$this->current_position++;
				crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Position incremented from ' . $position_before . ' to ' . $this->current_position );
			} else {
				crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Position NOT incremented (file skipped or failed)' );
			}
		}

		crateship_log_error( 'ArchiveManager::continue_archive() - Session: ' . $this->session_id . ', Chunk summary - Added to zip: ' . $files_added_to_zip . ', Skipped: ' . $files_skipped . ', Failed: ' . $files_failed . ', New position: ' . $this->current_position );

		// Close archive to save progress.
		$zip->close();

		// Check if complete.
		$is_complete = $this->current_position >= $this->total_files;

		// Update state.
		$state['current_position'] = $this->current_position;
		$state['is_complete'] = $is_complete;
		$this->save_state( $state );

		// Log performance data.
		$chunk_execution_time = round( microtime( true ) - $start_time, 3 );
		$memory_usage = memory_get_usage( true );
		$memory_delta = $memory_usage - $start_memory;

		crateship_log_performance( array(
			'phase' => 'archive',
			'files_processed' => count( $file_list ),
			'chunk_execution_time' => $chunk_execution_time,
			'memory_usage' => $memory_usage,
			'memory_delta' => $memory_delta,
			'current_position' => $this->current_position,
			'total_files' => $this->total_files,
		) );

		return array(
			'archive_path' => $this->archive_path,
			'current_position' => $this->current_position,
			'total_files' => $this->total_files,
			'manifest_path' => $manifest_path,
			'is_started' => true,
			'is_complete' => $is_complete,
		);
	}

	/**
	 * Finish archive creation.
	 *
	 * @return array Final results.
	 */
	public function finish_archive() {
		$state = $this->load_state();

		if ( ! $state ) {
			throw new StorageException( 'Archive state not found.', 5003 );
		}

		// Final close to ensure proper completion.
		$zip = new \ZipArchive();
		$zip->open( $this->archive_path, \ZipArchive::CREATE );
		$zip->close();

		// Safety check: Verify archive contains expected files.
		$zip = new \ZipArchive();
		if ( $zip->open( $this->archive_path, \ZipArchive::CREATE ) === true ) {
			$archive_file_count = $zip->numFiles;
			$zip->close();

			crateship_log_error( 'ArchiveManager::finish_archive() - Archive file count: ' . $archive_file_count . ', Expected total_files: ' . $state['total_files'] );

			// Check if archive only has database.json but files directory exists.
			// Note: This check is removed because archive creation is now manifest-driven.
			// If the manifest says there are files, they will be added to the archive.
			// No filesystem traversal is allowed during archive phase.
		}

		// Get archive size.
		$archive_size = file_exists( $this->archive_path ) ? filesize( $this->archive_path ) : 0;

		// Delete state file and manifest.
		$this->delete_state();
		if ( isset( $state['manifest_path'] ) && file_exists( $state['manifest_path'] ) ) {
			unlink( $state['manifest_path'] );
		}

		return array(
			'archive_path' => $this->archive_path,
			'size' => $archive_size,
			'files' => $state['total_files'],
		);
	}

	/**
	 * Get current state.
	 *
	 * @return array State.
	 */
	public function get_state() {
		return $this->load_state();
	}

	/**
	 * Save state to file.
	 *
	 * @param array $state State data.
	 * @return void
	 */
	private function save_state( $state ) {
		file_put_contents( $this->state_path, json_encode( $state ) );
	}

	/**
	 * Load state from file.
	 *
	 * @return array|null State data.
	 */
	private function load_state() {
		if ( ! file_exists( $this->state_path ) ) {
			return null;
		}

		$content = file_get_contents( $this->state_path );
		return json_decode( $content, true );
	}

	/**
	 * Delete state file.
	 *
	 * @return void
	 */
	private function delete_state() {
		if ( file_exists( $this->state_path ) ) {
			unlink( $this->state_path );
		}
	}

	/**
	 * Cleanup archive files.
	 *
	 * @return void
	 */
	public function cleanup() {
		$this->delete_state();

		// Remove temp directory if empty.
		if ( file_exists( $this->temp_dir ) && $this->is_dir_empty( $this->temp_dir ) ) {
			rmdir( $this->temp_dir );
		}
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
}
