<?php
/**
 * ExportManager
 *
 * Coordinates export services for complete migration export.
 *
 * @package Crateship\Services\Export
 */

namespace Crateship\Services\Export;

use Crateship\Services\Utilities\FileScannerService;
use Crateship\Services\Serialization\ZipArchiveService;
use Crateship\Exceptions\ExportException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ExportManager Class
 */
class ExportManager {

	/**
	 * Manifest manager.
	 *
	 * @var ExportManifestManager
	 */
	private $manifest_manager;

	/**
	 * Database export manager.
	 *
	 * @var DatabaseExportManager
	 */
	private $db_export_manager;

	/**
	 * Archive manager.
	 *
	 * @var ArchiveManager
	 */
	private $archive_manager;

	/**
	 * Lock manager.
	 *
	 * @var ExportLockManager
	 */
	private $lock_manager;

	/**
	 * File export service.
	 *
	 * @var FileExportService
	 */
	private $file_exporter;

	/**
	 * File scanner service.
	 *
	 * @var FileScannerService
	 */
	private $scanner;

	/**
	 * Export configuration.
	 *
	 * @var array
	 */
	private $config = array();

	/**
	 * Session ID for resumable exports.
	 *
	 * @var string
	 */
	private $session_id = '';

	/**
	 * Current position for chunked operations.
	 *
	 * @var int
	 */
	private $current_position = 0;

	/**
	 * Current export phase.
	 *
	 * @var string
	 */
	private $current_phase = 'scan';

	/**
	 * Export statistics.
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
		$this->scanner = new FileScannerService();
		$this->file_exporter = new FileExportService();
	}

	/**
	 * Set export configuration.
	 *
	 * @param array $config Export configuration.
	 * @return void
	 */
	public function set_config( $config ) {
		$defaults = array(
			'include_database' => true,
			'include_files' => true,
			'database_tables' => array(),
			'excluded_tables' => array(),
			'file_directories' => array(),
			// Always exclude this plugin's own folder from what gets
			// exported. Without this, a migration package includes the
			// migration plugin itself (since it's installed on the source
			// site) — and if "Restore Files" runs on import, that silently
			// overwrites/downgrades whatever version of this plugin is
			// currently running on the destination site with whatever
			// version happened to be on the source site, mid-request,
			// right as the import that's supposed to record its own
			// success is still executing.
			'excluded_files' => array( 'plugins/' . dirname( CRATESHIP_PLUGIN_BASENAME ), 'plugins/crateship-pro', 'uploads/crateship' ),
			'chunk_size' => 100,
			'compression_level' => 6,
			'temp_dir' => sys_get_temp_dir() . '/crateship',
			'output_file' => '',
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
	 * Execute export (chunked/resumable).
	 *
	 * @param array $options Export options.
	 * @return array Export results.
	 * @throws ExportException If export fails.
	 */
	public function export( $options = array() ) {
		
		// Merge options with config.
		$config = wp_parse_args( $options, $this->config );

		// Set session ID if provided.
		if ( isset( $options['session_id'] ) ) {
			$this->session_id = $options['session_id'];
		}

		// Initialize managers.
		$temp_dir = $config['temp_dir'];
		$export_dir = $temp_dir . '/' . $this->session_id;
		$this->manifest_manager = new ExportManifestManager( $this->session_id, $temp_dir );
		$this->db_export_manager = new DatabaseExportManager( $this->session_id, $temp_dir );
		$this->archive_manager = new ArchiveManager( $this->session_id, $temp_dir );
		$this->lock_manager = new ExportLockManager();
		

		// Configure file exporter with manifest.
		$this->file_exporter->set_manifest_manager( $this->manifest_manager );
		$this->file_exporter->set_chunk_size( $config['chunk_size'] );

		// Initialize statistics.
		$this->stats = array(
			'total_files' => 0,
			'exported_files' => 0,
			'total_size' => 0,
			'exported_size' => 0,
			'database_tables' => 0,
			'database_rows' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
			'phases' => array(),
		);

		try {
			// Determine current phase from options or default to scan.
			$this->current_phase = isset( $options['current_phase'] ) ? $options['current_phase'] : 'scan';

			// Debug logging before switch
			crateship_debug_log( '[SWITCH DEBUG] $this->current_phase: ' . var_export( $this->current_phase, true ) );
			crateship_debug_log( '[SWITCH DEBUG] gettype($this->current_phase): ' . gettype( $this->current_phase ) );
			crateship_debug_log( '[SWITCH DEBUG] strlen((string)$this->current_phase): ' . strlen( (string) $this->current_phase ) );
			crateship_debug_log( '[SWITCH DEBUG] array_keys($options): ' . var_export( array_keys( $options ), true ) );
			if ( isset( $options['current_phase'] ) ) {
				crateship_debug_log( '[SWITCH DEBUG] $options["current_phase"]: ' . var_export( $options['current_phase'], true ) );
			}
			crateship_debug_log( '[SWITCH DEBUG] isset($export_dir): ' . ( isset( $export_dir ) ? 'yes' : 'no' ) );
			if ( isset( $export_dir ) ) {
				crateship_debug_log( '[SWITCH DEBUG] $export_dir: ' . var_export( $export_dir, true ) );
			}

			// Execute based on current phase (state machine).
			switch ( $this->current_phase ) {
				case 'scan':
					return $this->execute_scan_phase( $config, $export_dir );

				case 'database':
					return $this->execute_database_phase( $config, $export_dir, $options );

				case 'files':
					return $this->execute_files_phase( $config, $export_dir, $options );

				case 'archive':
					return $this->execute_archive_phase( $config, $export_dir, $options );

				case 'complete':
					return $this->return_complete( $export_dir );

				default:
					$this->current_phase = 'scan';
					return $this->execute_scan_phase( $config, $export_dir );
			}

		} catch ( \Exception $e ) {
			// Do NOT cleanup on failure - allow resume.
			// Resources will be cleaned up on successful completion or manual cancellation.


			throw new ExportException(
				sprintf( 'Export failed: %s', $e->getMessage() ),
				2003,
				$e
			);
		}
	}

	/**
	 * Execute scan phase.
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @return array Scan results.
	 */
	private function execute_scan_phase( $config, $export_dir ) {
		$this->trigger_progress( 'phase_start', array(
			'phase' => 'scan',
			'message' => 'Scanning files...',
		) );

		$manifest_exists = file_exists( $this->manifest_manager->get_manifest_path() );
		
		if ( ! $manifest_exists ) {
			$scan_results = $this->scan_files( $config, $export_dir );
		} else {
			// Resume from existing manifest.
			$this->stats['total_files'] = $this->manifest_manager->get_total_files();
			$this->stats['total_size'] = $this->manifest_manager->get_total_size();
			$scan_results = array(
				'total_files' => $this->stats['total_files'],
				'total_size' => $this->stats['total_size'],
			);
		}

		$this->stats['phases']['scan'] = $scan_results;
		$this->current_phase = 'database';

		return $this->return_phase_result( $export_dir, null );
	}

	/**
	 * Execute database phase.
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @param array  $options Export options.
	 * @return array Database export results.
	 */
	private function execute_database_phase( $config, $export_dir, $options ) {
		crateship_log_error( 'DATABASE PHASE DEBUG: current_phase=' . $this->current_phase );
		crateship_log_error( 'DATABASE PHASE DEBUG: include_files=' . ( isset( $config['include_files'] ) ? ( $config['include_files'] ? 'true' : 'false' ) : 'not set' ) );

		$this->trigger_progress( 'phase_start', array(
			'phase' => 'database',
			'message' => 'Exporting database...',
		) );

		$db_results = $this->export_database_chunked( $config, $export_dir, $options );
		$this->stats['phases']['database'] = $db_results;

		if ( $db_results['is_complete'] ) {
			$next_phase = $config['include_files'] ? 'files' : 'archive';
			crateship_log_error( 'DATABASE PHASE DEBUG: Database complete, next_phase=' . $next_phase );
			$this->current_phase = $next_phase;
		}

		return $this->return_phase_result( $export_dir, $db_results );
	}

	/**
	 * Execute files phase.
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @param array  $options Export options.
	 * @return array File export results.
	 */
	private function execute_files_phase( $config, $export_dir, $options ) {
		try {
			crateship_debug_log( '[FILES PHASE] execute_files_phase() STARTED' );
			crateship_debug_log( '[FILES PHASE] manifest_manager exists: ' . ( $this->manifest_manager ? 'yes' : 'no' ) );
			if ( $this->manifest_manager ) {
				$manifest_path = $this->manifest_manager->get_manifest_path();
				crateship_debug_log( '[FILES PHASE] manifest_path: ' . $manifest_path );
				crateship_debug_log( '[FILES PHASE] manifest exists: ' . ( file_exists( $manifest_path ) ? 'yes' : 'no' ) );
			}

			$this->trigger_progress( 'phase_start', array(
				'phase' => 'files',
				'message' => 'Copying files...',
			) );

			$file_results = $this->export_files_chunked( $config, $export_dir, $options );
			$this->stats['phases']['files'] = $file_results;

			crateship_debug_log( '[FILES PHASE] file_results: ' . json_encode( $file_results ) );

			// Update current position from file results.
			if ( isset( $file_results['current_position'] ) ) {
				$this->current_position = $file_results['current_position'];
			}

			if ( $file_results['is_complete'] ) {
				$this->current_phase = 'archive';
			}

			return $this->return_phase_result( $export_dir, $file_results );
		} catch ( \Exception $e ) {
			crateship_debug_log( '[FILES PHASE] EXCEPTION: ' . get_class( $e ) );
			crateship_debug_log( '[FILES PHASE] EXCEPTION message: ' . $e->getMessage() );
			crateship_debug_log( '[FILES PHASE] EXCEPTION file: ' . $e->getFile() );
			crateship_debug_log( '[FILES PHASE] EXCEPTION line: ' . $e->getLine() );
			throw $e;
		}
	}

	/**
	 * Execute archive phase.
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @param array  $options Export options.
	 * @return array Archive results.
	 */
	private function execute_archive_phase( $config, $export_dir, $options ) {
		crateship_log_error( 'ARCHIVE PHASE DEBUG: execute_archive_phase() called' );
		crateship_log_error( 'ARCHIVE PHASE DEBUG: current_phase=' . $this->current_phase );

		$this->trigger_progress( 'phase_start', array(
			'phase' => 'archive',
			'message' => 'Creating archive...',
		) );

		// Debug export structure before archiving.
		$this->debug_export_structure( $export_dir );

		$archive_results = $this->create_archive_chunked( $config, $export_dir, $options );
		$this->stats['phases']['archive'] = $archive_results;

		if ( $archive_results['is_complete'] ) {
			$this->current_phase = 'complete';
		}

		return $this->return_phase_result( $export_dir, $archive_results );
	}

	/**
	 * Return complete result.
	 *
	 * @param string $export_dir Export directory.
	 * @return array Complete export results.
	 */
	private function return_complete( $export_dir ) {
		// Finalize statistics.
		$this->stats['end_time'] = microtime( true );
		$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

		$archive_path = isset( $this->stats['phases']['archive']['archive_path'] )
			? $this->stats['phases']['archive']['archive_path']
			: '';

		// Verify archive file exists before cleanup.
		// Archive is created in backups/ directory, not temp directory.
		// Cleanup only removes temporary files from temp directory.
		// IMPORTANT: Do not cleanup temp directory here. Let ExportController handle cleanup
		// after successful completion to avoid deleting database state during resumable exports.
		// The temp directory contains db_export_state.json which is needed for resumption.
		crateship_log_error( 'ExportManager::return_complete() - Archive path: ' . $archive_path . ', Temp dir: ' . $export_dir );
		crateship_log_error( 'ExportManager::return_complete() - Skipping temp directory cleanup to preserve resumable state.' );

		// Get db_state and archive_state from stats if available.
		$db_state = isset( $this->stats['phases']['database']['db_state'] ) 
			? $this->stats['phases']['database']['db_state'] 
			: array();
		$archive_state = isset( $this->stats['phases']['archive']['archive_state'] ) 
			? $this->stats['phases']['archive']['archive_state'] 
			: array();

		return array(
			'success' => true,
			'export_id' => $this->session_id,
			'archive_path' => $archive_path,
			'statistics' => $this->stats,
			'manifest_path' => $this->manifest_manager ? $this->manifest_manager->get_manifest_path() : '',
			'current_phase' => 'complete',
			'current_position' => $this->current_position,
			'total_files' => $this->stats['total_files'],
			'current_dir_index' => 0,
			'db_state' => $db_state,
			'archive_state' => $archive_state,
			'is_complete' => true,
		);
	}

	/**
	 * Return phase result with standard format.
	 *
	 * @param string $export_dir Export directory.
	 * @param array  $phase_results Phase-specific results.
	 * @return array Phase result.
	 */
	private function return_phase_result( $export_dir, $phase_results ) {
		$result = array(
			'export_id' => $this->session_id,
			'statistics' => $this->stats,
			'manifest_path' => $this->manifest_manager ? $this->manifest_manager->get_manifest_path() : '',
			'current_phase' => $this->current_phase,
			'current_position' => $this->current_position,
			'total_files' => $this->stats['total_files'],
			'current_dir_index' => 0,
			'is_complete' => false,
			'db_state' => array(),
		);

		// Only set archive_state if we're in archive phase or if phase_results contains it.
		// This prevents overwriting valid archive_state with empty array during files phase.
		if ( $this->current_phase === 'archive' || ( isset( $phase_results['archive_state'] ) && ! empty( $phase_results['archive_state'] ) ) ) {
			$result['archive_state'] = isset( $phase_results['archive_state'] ) ? $phase_results['archive_state'] : array();
		}

		// Set db_state if phase_results contains it (database phase)
		if ( isset( $phase_results['db_state'] ) ) {
			$result['db_state'] = $phase_results['db_state'];
		}

		// Merge phase-specific results (they override defaults).
		if ( $phase_results ) {
			$result = array_merge( $result, $phase_results );
		}

		return $result;
	}

	/**
	 * Scan files.
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @return array Scan results.
	 */
	private function scan_files( $config, $export_dir ) {
		$directories = $config['file_directories'];
		if ( empty( $directories ) ) {
			$directories = array_values( crateship_content_roots() );
		}

		$scan_results = array(
			'total_files' => 0,
			'total_size' => 0,
		);

		foreach ( $directories as $directory ) {
			if ( ! file_exists( $directory ) ) {
				continue;
			}

			try {
				// Use ExportManifestManager to create filesystem-based manifest.
				// This avoids loading all files into memory.
				$files_added = $this->manifest_manager->create_manifest(
					$directory,
					$config['excluded_files'],
					$export_dir
				);

				$scan_results['total_files'] += $files_added;
				$scan_results['total_size'] += $this->manifest_manager->get_total_size();

				$this->trigger_progress( 'scan_complete', array(
					'directory' => $directory,
					'files' => $files_added,
					'size' => $this->manifest_manager->get_total_size(),
				) );

			} catch ( \Exception $e ) {
				throw new ExportException(
					sprintf( 'Failed to scan directory %s: %s', $directory, $e->getMessage() ),
					2004,
					$e
				);
			}
		}

		// Mark manifest as complete after all directories are scanned.
		// This prevents regeneration during polling/continuation.
		$this->manifest_manager->mark_manifest_complete();

		$this->stats['total_files'] = $scan_results['total_files'];
		$this->stats['total_size'] = $scan_results['total_size'];

		return $scan_results;
	}

	/**
	 * Export database (chunked/resumable).
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @param array  $options Export options.
	 * @return array Database export results.
	 */
	private function export_database_chunked( $config, $export_dir, $options = array() ) {
		
		// Configure database export manager.
		$db_export_manager = $this->db_export_manager;
		$db_export_manager->set_chunk_size( $config['chunk_size'] );
		if ( ! empty( $config['database_tables'] ) ) {
			$db_export_manager->set_tables( $config['database_tables'] );
		}
		if ( ! empty( $config['excluded_tables'] ) ) {
			$db_export_manager->set_excluded_tables( $config['excluded_tables'] );
		}
		$db_export_manager->set_chunk_size( $config['chunk_size'] );

		// Check if starting or continuing.
		$db_state = isset( $options['db_state'] ) ? $options['db_state'] : null;

		if ( ! $db_state || ! $db_state['is_started'] ) {
			// Start database export.
			$results = $this->db_export_manager->start_export();
		} else {
			// Continue database export.
			$results = $this->db_export_manager->continue_export();
		}

		// If complete, save to file.
		crateship_debug_log( '[DB EXPORT CHUNKED] results[is_complete]=' . ( isset( $results['is_complete'] ) ? ( $results['is_complete'] ? 'true' : 'false' ) : 'not set' ) );
		if ( $results['is_complete'] ) {
			$sql_file = $export_dir . '/database.sql';
			$final_results = $this->db_export_manager->finish_export( $sql_file );
			$final_rows = $final_results['rows'];
			
			
			// Copy SQL file from temp directory to export directory
			$db_state = $this->db_export_manager->get_state();
			
			if ( isset( $db_state['sql_file'] ) ) {
				if ( file_exists( $db_state['sql_file'] ) ) {
				}
			}
			
			if ( isset( $db_state['sql_file'] ) && file_exists( $db_state['sql_file'] ) ) {
				copy( $db_state['sql_file'], $sql_file );
				if ( file_exists( $sql_file ) ) {
				}
			} else {
			}
			
			return array(
				'tables' => $final_results['tables'],
				'rows' => $final_rows,
				'exported_rows' => $final_rows,
				'total_rows' => $final_rows,
				'size' => filesize( $db_file ),
				'file' => $db_file,
				'sql_file' => $sql_file,
				'is_complete' => true,
				'db_state' => $this->db_export_manager->get_state(),
			);
		}

		$exported_rows = $results['exported_rows'];
		$total_rows = $results['total_rows'];
		return array(
			'tables' => $results['total_tables'],
			'rows' => $exported_rows,
			'exported_rows' => $exported_rows,
			'total_rows' => $total_rows,
			'is_complete' => false,
			'db_state' => $this->db_export_manager->get_state(),
		);
	}

	/**
	 * Export files (chunked/resumable).
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @param array  $options Export options including session data.
	 * @return array File export results.
	 */
	private function export_files_chunked( $config, $export_dir, $options = array() ) {
		try {
			$directories = $config['file_directories'];
			if ( empty( $directories ) ) {
				$directories = array_values( crateship_content_roots() );
			}

			$file_results = array(
				'copied_files' => 0,
				'copied_size' => 0,
				'current_position' => 0,
				'total_files' => 0,
				'is_complete' => false,
			);

			// Manifest-driven architecture: process all files from manifest at once.
			// No directory-by-directory processing - manifest contains all files from all directories.
			$files_dir = $export_dir . '/wp-content';

			// Configure file exporter with unified destination.
			// Source directory is the first directory in the list (or the first package root).
			$source_directory = $directories[0];
			$this->file_exporter->set_source_dir( $source_directory );
			$this->file_exporter->set_destination_dir( $files_dir );
			$this->file_exporter->set_excludes( $config['excluded_files'] );
			$this->file_exporter->set_chunk_size( $config['chunk_size'] ?? 100 );
			$this->file_exporter->set_progress_callback( array( $this, 'handle_file_progress' ) );

			// Ensure manifest manager is set on file exporter.
			if ( $this->manifest_manager ) {
				$this->file_exporter->set_manifest_manager( $this->manifest_manager );
			}

			// Restore state if resuming.
			if ( isset( $options['current_position'] ) ) {
				$this->file_exporter->set_current_position( $options['current_position'] );
			}

			// Copy chunk of files from manifest.
			$copy_options = array(
				'preserve_permissions' => true,
				'preserve_timestamps' => true,
				'excludes' => $config['excluded_files'],
			);

			$results = $this->file_exporter->copy( $copy_options );

			$file_results['copied_files'] = $results['statistics']['copied_files'];
			$file_results['copied_size'] = $results['statistics']['copied_size'];
			$file_results['current_position'] = $results['current_position'];
			$file_results['total_files'] = $results['total_files'];
			$file_results['is_complete'] = $results['is_complete'];
			$file_results['manifest_path'] = isset( $results['manifest_path'] ) ? $results['manifest_path'] : '';

			// Add manifest path for resumption.
			if ( $this->manifest_manager ) {
				$file_results['manifest_path'] = $this->manifest_manager->get_manifest_path();
			}

			$this->stats['exported_files'] = $file_results['copied_files'];
			$this->stats['exported_size'] = $file_results['copied_size'];

			return $file_results;
		} catch ( \Exception $e ) {
			throw $e;
		}
	}

	/**
	 * Create archive (chunked/resumable).
	 *
	 * @param array  $config Export configuration.
	 * @param string $export_dir Export directory.
	 * @param array  $options Export options.
	 * @return array Archive results.
	 */
	private function create_archive_chunked( $config, $export_dir, $options = array() ) {
		crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', Starting archive chunked processing' );

		// Determine output file path.
		$output_file = $config['output_file'];
		if ( empty( $output_file ) ) {
			$output_file = CRATESHIP_DATA_DIR . 'backups/export_' . gmdate( 'Y-m-d_H-i-s' ) . '.zip';
		}

		// Configure archive manager.
		$this->archive_manager->set_archive_path( $output_file );
		$this->archive_manager->set_chunk_size( $config['chunk_size'] );
		$this->archive_manager->set_compression_level( $config['compression_level'] );
		$this->archive_manager->set_archive_prefix( '' );

		// Collect files to archive.
		$files_to_archive = array();

		// Add SQL file.
		$sql_file = $export_dir . '/database.sql';
		if ( file_exists( $sql_file ) ) {
			$files_to_archive[] = $sql_file;
			crateship_debug_log( '[Crateship] ExportManager - Adding SQL file to archive: ' . $sql_file );
		}

		// Add manifest.json (source prefix / URLs) so the importer can rewrite correctly.
		try {
			$manifest_json = \Crateship\Services\Migration\MigrationManifest::write( $export_dir );
			$files_to_archive[] = $manifest_json;
		} catch ( \Exception $e ) {
			crateship_log_error( 'ExportManager - could not write manifest.json: ' . $e->getMessage() );
		}

		// Add copied files directory.
		$files_export_dir = $export_dir . '/wp-content';
		crateship_log_error( 'ARCHIVE PHASE DEBUG: files_export_dir=' . $files_export_dir );
		crateship_log_error( 'ARCHIVE PHASE DEBUG: files_export_dir exists=' . ( file_exists( $files_export_dir ) ? 'yes' : 'no' ) );

		if ( file_exists( $files_export_dir ) ) {
			crateship_log_error( 'ARCHIVE PHASE DEBUG: Files directory exists, will be archived via manifest' );
		} else {
			crateship_log_error( 'ARCHIVE PHASE DEBUG: WARNING - files_export_dir does not exist, no WordPress files will be archived' );
		}

		$this->archive_manager->set_files( $files_to_archive );

		// Pass file copy manifest to archive manager to avoid directory enumeration.
		if ( $this->manifest_manager ) {
			$file_copy_manifest_path = $this->manifest_manager->get_manifest_path();
			crateship_log_error( 'ExportManager::create_archive_chunked() - Setting file copy manifest: ' . $file_copy_manifest_path );
			$this->archive_manager->set_file_copy_manifest( $file_copy_manifest_path );
		}

		// Check if starting or continuing.
		$archive_state = isset( $options['archive_state'] ) ? $options['archive_state'] : null;

		crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', Archive state: ' . json_encode( $archive_state ) );

		if ( ! $archive_state || ! $archive_state['is_started'] ) {
			// Start archive creation.
			crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', Calling start_archive()' );
			$results = $this->archive_manager->start_archive( $output_file );
			crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', start_archive() returned: ' . json_encode( $results ) );

			// Process first chunk immediately after starting.
			// This ensures progress moves on the first request instead of requiring a second request.
			if ( ! $results['is_complete'] ) {
				crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', Processing first chunk after start_archive()' );
				$results = $this->archive_manager->continue_archive();
				crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', continue_archive() (first chunk) returned: ' . json_encode( $results ) );
			}
		} else {
			// Continue archive creation.
			crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', Calling continue_archive()' );
			$results = $this->archive_manager->continue_archive();
			crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', continue_archive() returned: ' . json_encode( $results ) );
		}

		crateship_log_error( 'ExportManager::create_archive_chunked() - Session: ' . $this->session_id . ', Final results: ' . json_encode( $results ) );

		// If complete, finish archive.
		if ( $results['is_complete'] ) {
			$final_results = $this->archive_manager->finish_archive();
			return array(
				'archive_path' => $final_results['archive_path'],
				'size' => $final_results['size'],
				'files' => $final_results['files'],
				'is_complete' => true,
				'archive_state' => $results,
			);
		}

		return array(
			'archive_path' => $output_file,
			'current_position' => $results['current_position'],
			'total_files' => $results['total_files'],
			'is_complete' => false,
			'archive_state' => $results,
			'current_phase' => 'archive', // Ensure phase is set for continuation
		);
	}

	/**
	 * Handle database export progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_db_progress( $event, $data, $stats ) {
		$this->trigger_progress( 'database_' . $event, $data );
	}

	/**
	 * Handle file export progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_file_progress( $event, $data, $stats ) {
		$this->trigger_progress( 'file_' . $event, $data );
	}

	/**
	 * Handle zip archive progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_zip_progress( $event, $data, $stats ) {
		$this->trigger_progress( 'archive_' . $event, $data );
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
	 * Cleanup temporary directory.
	 *
	 * @param string $directory Directory to cleanup.
	 * @return void
	 */
	private function cleanup_temp_dir( $directory ) {
		if ( ! file_exists( $directory ) ) {
			return;
		}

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
			crateship_log_error( 'Error cleaning temp directory: ' . $e->getMessage() );
		}
	}

	/**
	 * Get export statistics.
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
	 * Debug export structure - diagnostic method.
	 *
	 * @param string $export_dir Export directory path.
	 * @return void
	 */
	private function debug_export_structure( $export_dir ) {
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: export_dir=' . $export_dir );
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: export_dir exists=' . ( file_exists( $export_dir ) ? 'yes' : 'no' ) );

		$sql_file = $export_dir . '/database.sql';
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: database.sql path=' . $sql_file );
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: database.sql exists=' . ( file_exists( $sql_file ) ? 'yes' : 'no' ) );
		if ( file_exists( $sql_file ) ) {
			crateship_log_error( 'DEBUG EXPORT STRUCTURE: database.sql size=' . filesize( $sql_file ) . ' bytes' );
		}

		$files_dir = $export_dir . '/wp-content';
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: files_dir=' . $files_dir );
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: files_dir exists=' . ( file_exists( $files_dir ) ? 'yes' : 'no' ) );
		crateship_log_error( 'DEBUG EXPORT STRUCTURE: Note: File enumeration removed - archive is now manifest-driven' );
	}

	/**
	 * Get file scanner service.
	 *
	 * @return FileScannerService
	 */
	public function get_scanner() {
		return $this->scanner;
	}

	/**
	 * Get session ID.
	 *
	 * @return string
	 */
	public function get_session_id() {
		return $this->session_id;
	}

	/**
	 * Set session ID.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	public function set_session_id( $session_id ) {
		$this->session_id = $session_id;
	}

	/**
	 * Get database exporter service.
	 *
	 * @return DatabaseExportService
	 */
	public function get_db_exporter() {
		return $this->db_exporter;
	}

	/**
	 * Get file exporter service.
	 *
	 * @return FileExportService
	 */
	public function get_file_exporter() {
		return $this->file_exporter;
	}

	/**
	 * Get zip service.
	 *
	 * @return ZipArchiveService
	 */
	public function get_zip_service() {
		return $this->zip_service;
	}
}
