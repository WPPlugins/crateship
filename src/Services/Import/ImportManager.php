<?php
/**
 * ImportManager
 *
 * Coordinates import operations: upload, validation, and extraction.
 *
 * @package Crateship\Services\Import
 */

namespace Crateship\Services\Import;

use Crateship\Controllers\Ajax\UploadManager;
use Crateship\Controllers\Ajax\ChunkUploadController;
use Crateship\Services\Validation\ArchiveValidator;
use Crateship\Services\Validation\ManifestReader;
use Crateship\Services\Serialization\ZipExtractor;
use Crateship\Exceptions\ImportException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ImportManager Class
 */
class ImportManager {

	/**
	 * Upload manager.
	 *
	 * @var UploadManager
	 */
	private $upload_manager;

	/**
	 * Chunk upload controller.
	 *
	 * @var ChunkUploadController
	 */
	private $chunk_upload_controller;

	/**
	 * Archive validator.
	 *
	 * @var ArchiveValidator
	 */
	private $archive_validator;

	/**
	 * Manifest reader.
	 *
	 * @var ManifestReader
	 */
	private $manifest_reader;

	/**
	 * Zip extractor.
	 *
	 * @var ZipExtractor
	 */
	private $zip_extractor;

	/**
	 * Import configuration.
	 *
	 * @var array
	 */
	private $config = array();

	/**
	 * Import statistics.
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
	 */
	public function __construct() {
		// Initialize default configuration.
		$this->set_config( array() );
		// Services will be initialized as needed.
	}

	/**
	 * Set import configuration.
	 *
	 * @param array $config Import configuration.
	 * @return void
	 */
	public function set_config( $config ) {
		$defaults = array(
			'use_chunk_upload' => true,
			'chunk_threshold' => 2147483648, // 2GB
			'temp_dir' => CRATESHIP_DATA_DIR . 'temp',
			'extraction_dir' => CRATESHIP_DATA_DIR . 'temp/extracted',
			'preserve_permissions' => true,
			'overwrite' => false,
			'exclude_patterns' => array(),
		);

		$this->config = wp_parse_args( $config, $defaults );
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
	 * Initialize upload manager.
	 *
	 * @return void
	 */
	private function init_upload_manager() {
		if ( ! $this->upload_manager ) {
			$plugin = crateship();
			$this->upload_manager = new UploadManager( $plugin );
		}
	}

	/**
	 * Initialize chunk upload controller.
	 *
	 * @return void
	 */
	private function init_chunk_upload_controller() {
		if ( ! $this->chunk_upload_controller ) {
			$plugin = crateship();
			$this->chunk_upload_controller = new ChunkUploadController( $plugin );
		}
	}

	/**
	 * Initialize archive validator.
	 *
	 * @return void
	 */
	private function init_archive_validator() {
		if ( ! $this->archive_validator ) {
			$this->archive_validator = new ArchiveValidator();
		}
	}

	/**
	 * Initialize manifest reader.
	 *
	 * @return void
	 */
	private function init_manifest_reader() {
		if ( ! $this->manifest_reader ) {
			$this->manifest_reader = new ManifestReader();
		}
	}

	/**
	 * Initialize zip extractor.
	 *
	 * @return void
	 */
	private function init_zip_extractor() {
		if ( ! $this->zip_extractor ) {
			$this->zip_extractor = new ZipExtractor();
		}
	}

	/**
	 * Execute import process.
	 *
	 * @param string $archive_path Path to archive (if already uploaded).
	 * @param array  $options Import options.
	 * @return array Import results.
	 * @throws ImportException If import fails.
	 */
	public function import( $archive_path = '', $options = array() ) {
		// Merge options with config.
		$options = wp_parse_args( $options, $this->config );

		// Initialize statistics.
		$this->stats = array(
			'upload_size' => 0,
			'upload_duration' => 0,
			'validation_passed' => false,
			'extraction_completed' => false,
			'files_extracted' => 0,
			'extraction_duration' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
			'phases' => array(),
		);

		try {
			// Phase 1: Upload (if archive path not provided).
			if ( empty( $archive_path ) ) {
				$this->trigger_progress( 'phase_start', array(
					'phase' => 'upload',
					'message' => 'Uploading archive...',
				) );

				$archive_path = $this->handle_upload( $options );
				$this->stats['phases']['upload'] = array(
					'status' => 'complete',
					'archive_path' => $archive_path,
				);
			} else {
				$this->stats['phases']['upload'] = array(
					'status' => 'skipped',
					'archive_path' => $archive_path,
				);
			}

			// Phase 2: Validate archive.
			$this->trigger_progress( 'phase_start', array(
				'phase' => 'validation',
				'message' => 'Validating archive...',
			) );

			$validation_results = $this->validate_archive( $archive_path );
			$this->stats['validation_passed'] = $validation_results['is_valid'];
			$this->stats['phases']['validation'] = $validation_results;

			if ( ! $validation_results['is_valid'] ) {
				throw new ImportException(
					sprintf( 'Archive validation failed: %s', implode( ', ', $validation_results['errors'] ) ),
					3001
				);
			}

			// Phase 3: Extract archive.
			$this->trigger_progress( 'phase_start', array(
				'phase' => 'extraction',
				'message' => 'Extracting archive...',
			) );

			$extraction_results = $this->extract_archive( $archive_path, $options );
			$this->stats['extraction_completed'] = true;
			$this->stats['files_extracted'] = $extraction_results['statistics']['extracted_files'];
			$this->stats['phases']['extraction'] = $extraction_results;

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

			return array(
				'success' => true,
				'archive_path' => $archive_path,
				'extraction_dir' => $extraction_results['destination'],
				'statistics' => $this->stats,
			);

		} catch ( \Exception $e ) {
			// Cleanup on failure.
			$this->cleanup_on_failure( $archive_path, $options );

			throw new ImportException(
				sprintf( 'Import failed: %s', $e->getMessage() ),
				3003,
				$e
			);
		}
	}

	/**
	 * Handle upload phase.
	 *
	 * @param array $options Import options.
	 * @return string Uploaded archive path.
	 * @throws ImportException If upload fails.
	 */
	private function handle_upload( $options ) {
		// Upload should be handled via AJAX by UploadManager/ChunkUploadController.
		// This method is for when upload is initiated programmatically.
		// For now, throw an exception as upload should be done via AJAX.
		throw new ImportException(
			'Upload must be initiated via AJAX. Use UploadManager or ChunkUploadController directly.',
			3001
		);
	}

	/**
	 * Validate archive.
	 *
	 * @param string $archive_path Archive path.
	 * @return array Validation results.
	 */
	private function validate_archive( $archive_path ) {
		$this->init_archive_validator();

		// Validate archive.
		$results = $this->archive_validator->validate( $archive_path );

		// Read manifest if present.
		if ( isset( $results['manifest'] ) && $results['manifest'] ) {
			$this->init_manifest_reader();
			$this->manifest_reader->load_from_array( $results['manifest'] );

			// Check compatibility.
			$compatibility = $this->manifest_reader->check_compatibility();
			$results['compatibility'] = $compatibility;

			// Add compatibility issues as warnings.
			foreach ( $compatibility['issues'] as $issue ) {
				if ( $issue['type'] === 'error' ) {
					$results['errors'][] = $issue['message'];
				} else {
					$results['warnings'][] = $issue['message'];
				}
			}
		}

		return $results;
	}

	/**
	 * Extract archive.
	 *
	 * @param string $archive_path Archive path.
	 * @param array  $options Import options.
	 * @return array Extraction results.
	 * @throws ImportException If extraction fails.
	 */
	private function extract_archive( $archive_path, $options ) {
		$this->init_zip_extractor();

		// Set progress callback.
		$this->zip_extractor->set_progress_callback( array( $this, 'handle_extraction_progress' ) );

		// Configure extractor.
		$this->zip_extractor->set_preserve_permissions( $options['preserve_permissions'] );
		$this->zip_extractor->set_overwrite( $options['overwrite'] );

		// Create extraction directory.
		$extraction_dir = $options['extraction_dir'] . '/' . uniqid( 'import_', true );
		if ( ! wp_mkdir_p( $extraction_dir ) ) {
			throw new ImportException(
				sprintf( 'Failed to create extraction directory: %s', $extraction_dir ),
				3002
			);
		}

		// Extract archive.
		$extraction_options = array(
			'preserve_permissions' => $options['preserve_permissions'],
			'overwrite' => $options['overwrite'],
			'exclude_patterns' => $options['exclude_patterns'],
		);

		$results = $this->zip_extractor->extract( $archive_path, $extraction_dir, $extraction_options );

		return $results;
	}

	/**
	 * Handle validation progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_validation_progress( $event, $data, $stats ) {
		$this->trigger_progress( 'validation_' . $event, $data );
	}

	/**
	 * Handle extraction progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_extraction_progress( $event, $data, $stats ) {
		$this->trigger_progress( 'extraction_' . $event, $data );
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
	 * Cleanup on failure.
	 *
	 * @param string $archive_path Archive path.
	 * @param array  $options Import options.
	 * @return void
	 */
	private function cleanup_on_failure( $archive_path, $options ) {
		// Remove extraction directory.
		if ( isset( $options['extraction_dir'] ) && file_exists( $options['extraction_dir'] ) ) {
			$this->remove_directory( $options['extraction_dir'] );
		}

		// Optionally remove uploaded archive.
		if ( isset( $options['cleanup_archive'] ) && $options['cleanup_archive'] && file_exists( $archive_path ) ) {
			unlink( $archive_path );
		}
	}

	/**
	 * Remove directory recursively.
	 *
	 * @param string $directory Directory path.
	 * @return void
	 */
	private function remove_directory( $directory ) {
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
			crateship_log_error( 'Error removing directory: ' . $e->getMessage() );
		}
	}

	/**
	 * Get import statistics.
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
	 * Get upload manager.
	 *
	 * @return UploadManager
	 */
	public function get_upload_manager() {
		$this->init_upload_manager();
		return $this->upload_manager;
	}

	/**
	 * Get chunk upload controller.
	 *
	 * @return ChunkUploadController
	 */
	public function get_chunk_upload_controller() {
		$this->init_chunk_upload_controller();
		return $this->chunk_upload_controller;
	}

	/**
	 * Get archive validator.
	 *
	 * @return ArchiveValidator
	 */
	public function get_archive_validator() {
		$this->init_archive_validator();
		return $this->archive_validator;
	}

	/**
	 * Get manifest reader.
	 *
	 * @return ManifestReader
	 */
	public function get_manifest_reader() {
		$this->init_manifest_reader();
		return $this->manifest_reader;
	}

	/**
	 * Get zip extractor.
	 *
	 * @return ZipExtractor
	 */
	public function get_zip_extractor() {
		$this->init_zip_extractor();
		return $this->zip_extractor;
	}

	/**
	 * Validate uploaded archive before import.
	 *
	 * @param string $archive_path Archive path.
	 * @return array Validation results.
	 */
	public function validate_uploaded_archive( $archive_path ) {
		$this->init_archive_validator();
		return $this->archive_validator->validate( $archive_path );
	}

	/**
	 * Read manifest from archive.
	 *
	 * @param string $archive_path Archive path.
	 * @return array Manifest data.
	 */
	public function read_manifest_from_archive( $archive_path ) {
		$this->init_zip_extractor();

		// Extract manifest to temp location.
		$temp_dir = $this->config['temp_dir'] . '/' . uniqid( 'manifest_', true );
		wp_mkdir_p( $temp_dir );

		$zip = new \ZipArchive();
		$result = $zip->open( $archive_path );

		if ( $result !== true ) {
			$this->remove_directory( $temp_dir );
			return array();
		}

		$manifest_content = $zip->getFromName( 'manifest.json' );
		$zip->close();

		if ( $manifest_content === false ) {
			$this->remove_directory( $temp_dir );
			return array();
		}

		$this->init_manifest_reader();
		$manifest = json_decode( $manifest_content, true );

		$this->remove_directory( $temp_dir );

		return is_array( $manifest ) ? $manifest : array();
	}
}
