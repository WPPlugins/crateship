<?php
/**
 * RestoreCoordinator
 *
 * Coordinates restore operations across multiple services.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

use Crateship\Services\Validation\ManifestReader;
use Crateship\Services\Validation\ArchiveValidator;
use Crateship\Exceptions\RecoveryException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RestoreCoordinator Class
 */
class RestoreCoordinator {

	/**
	 * File restore service.
	 *
	 * @var FileRestoreService
	 */
	private $file_restore_service;

	/**
	 * Database restore manager.
	 *
	 * @var DatabaseRestoreManager
	 */
	private $database_restore_manager;

	/**
	 * Restore conflict resolver.
	 *
	 * @var RestoreConflictResolver
	 */
	private $conflict_resolver;

	/**
	 * Restore validator.
	 *
	 * @var RestoreValidator
	 */
	private $restore_validator;

	/**
	 * Permission manager.
	 *
	 * @var PermissionManager
	 */
	private $permission_manager;

	/**
	 * Cleanup service.
	 *
	 * @var CleanupService
	 */
	private $cleanup_service;

	/**
	 * Backup integrity service.
	 *
	 * @var BackupIntegrityService
	 */
	private $backup_integrity_service;

	/**
	 * Rollback manager.
	 *
	 * @var RollbackManager
	 */
	private $rollback_manager;

	/**
	 * Restore logger.
	 *
	 * @var RestoreLogger
	 */
	private $logger;

	/**
	 * Restore configuration.
	 *
	 * @var array
	 */
	private $config = array();

	/**
	 * Restore statistics.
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
		// Services will be initialized as needed.
	}

	/**
	 * Set restore configuration.
	 *
	 * @param array $config Restore configuration.
	 * @return void
	 */
	public function set_config( $config ) {
		$defaults = array(
			'source_dir' => '',
			'archive_path' => '',
			'conflict_strategy' => 'ask',
			'preserve_timestamps' => true,
			'preserve_permissions' => true,
			'chunk_size' => 100,
			'resume' => false,
			'resume_session_id' => '',
			'validate_before_restore' => true,
			'verify_integrity' => true,
			'cleanup_after_restore' => true,
			'log_level' => 'info',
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
	 * Initialize file restore service.
	 *
	 * @return void
	 */
	private function init_file_restore_service() {
		if ( ! $this->file_restore_service ) {
			$this->file_restore_service = new FileRestoreService( $this->config['source_dir'] );
			$this->file_restore_service->set_chunk_size( $this->config['chunk_size'] );
			$this->file_restore_service->set_preserve_timestamps( $this->config['preserve_timestamps'] );
			$this->file_restore_service->set_preserve_permissions( $this->config['preserve_permissions'] );
			$this->file_restore_service->set_progress_callback( array( $this, 'handle_file_restore_progress' ) );
		}
	}

	/**
	 * Initialize database restore manager.
	 *
	 * @return void
	 */
	private function init_database_restore_manager() {

		if ( ! $this->database_restore_manager ) {
			$this->database_restore_manager = new DatabaseRestoreManager();
		}
	}
	/**
	 * Initialize conflict resolver.
	 *
	 * @return void
	 */
	private function init_conflict_resolver() {
		if ( ! $this->conflict_resolver ) {
			$this->conflict_resolver = new RestoreConflictResolver(
				$this->config['source_dir'],
				dirname( crateship_content_roots()['plugins'] )
			);
			$this->conflict_resolver->set_strategy( $this->config['conflict_strategy'] );
		}
	}

	/**
	 * Initialize restore validator.
	 *
	 * @return void
	 */
	private function init_restore_validator() {
		if ( ! $this->restore_validator ) {
			$this->restore_validator = new RestoreValidator( $this->config['source_dir'] );
		}
	}

	/**
	 * Initialize permission manager.
	 *
	 * @return void
	 */
	private function init_permission_manager() {
		if ( ! $this->permission_manager ) {
			$this->permission_manager = new PermissionManager();
		}
	}

	/**
	 * Initialize cleanup service.
	 *
	 * @return void
	 */
	private function init_cleanup_service() {
		if ( ! $this->cleanup_service ) {
			$this->cleanup_service = new CleanupService();
		}
	}

	/**
	 * Initialize backup integrity service.
	 *
	 * @return void
	 */
	private function init_backup_integrity_service() {
		if ( ! $this->backup_integrity_service ) {
			$this->backup_integrity_service = new BackupIntegrityService( $this->config['archive_path'] );
		}
	}

	/**
	 * Initialize restore logger.
	 *
	 * @return void
	 */
	private function init_logger() {
		if ( ! $this->logger ) {
			$this->logger = new RestoreLogger();
		}
	}

	/**
	 * Initialize rollback manager.
	 *
	 * @return void
	 */
	private function init_rollback_manager() {
		if ( ! $this->rollback_manager ) {
			$this->rollback_manager = new RollbackManager();
		}
	}

	/**
	 * Execute restore process.
	 *
	 * @param array $options Restore options.
	 * @return array Restore results.
	 * @throws RecoveryException If restore fails.
	 */
	public function restore( $options = array() ) {
		// Merge options with config.
		$options = wp_parse_args( $options, $this->config );

		// Initialize statistics.
		$this->stats = array(
			'files_restored' => 0,
			'conflicts_resolved' => 0,
			'validation_passed' => false,
			'integrity_verified' => false,
			'permissions_fixed' => 0,
			'cleanup_completed' => false,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		// Initialize logger.
		$this->init_logger();
		$this->logger->log_step( 'restore_start', array( 'options' => $options ) );

		try {
			// Phase 1: Verify backup integrity.
			if ( $options['verify_integrity'] ) {
				$this->logger->log_step( 'integrity_verification_start' );
				$this->verify_integrity();
				$this->stats['integrity_verified'] = true;
				$this->logger->log_success( 'Integrity verification passed' );
			}

			// Phase 2: Validate extraction.
			if ( $options['validate_before_restore'] ) {
				$this->logger->log_step( 'validation_start' );
				$this->validate_extraction();
				$this->stats['validation_passed'] = true;
				$this->logger->log_success( 'Validation passed' );
			}

			// Phase 3: Resolve conflicts.
			$this->logger->log_step( 'conflict_resolution_start' );
			$this->resolve_conflicts();
			$this->logger->log_success( 'Conflicts resolved' );

			/*
			|--------------------------------------------------------------------------
			| Phase 4 : Restore Database
			|--------------------------------------------------------------------------
			*/

			if ( ! empty( $options['restore_database'] )
				&& ! empty( $options['database_sql_file'] )
				&& file_exists( $options['database_sql_file'] ) ) {

				$this->logger->log_step( 'database_restore_start' );

				// Initialize rollback manager before database restore.
				$this->init_rollback_manager();

				try {
					// Prefix/URL aware preparation: manifest, destination backup (before any write).
					$migration_ctx = \Crateship\Services\Migration\MigrationService::prepare_import(
						$options['database_sql_file'],
						dirname( $options['database_sql_file'] ),
						array(
							'old_url' => isset( $options['old_url'] ) ? $options['old_url'] : '',
							'new_url' => isset( $options['new_url'] ) ? $options['new_url'] : '',
						)
					);
					$options['migration_context'] = $migration_ctx;
					$this->logger->log_step( 'destination_backup_done', array( 'backup' => $migration_ctx['backup_file'] ) );

					$db_restore_results = $this->restore_database( $options );

					$post = \Crateship\Services\Migration\MigrationService::finalize_import( $migration_ctx );
					$this->logger->log_step( 'post_import_done', $post );

					$this->logger->log_success(
						'Database restored',
						$db_restore_results['statistics'] ?? array()
					);
				} catch ( \Exception $e ) {
					$this->logger->log_error( 'Database restore failed: ' . $e->getMessage() );
					// Trigger rollback on database failure.
					$this->perform_rollback();
					throw $e;
				}
			}

			/*
			|--------------------------------------------------------------------------
			| Phase 5 : Fix Permissions
			|--------------------------------------------------------------------------
			*/

			$this->logger->log_step( 'permission_fix_start' );
			$this->fix_permissions();
			$this->logger->log_success( 'Permissions fixed' );

			/*
			|--------------------------------------------------------------------------
			| Phase 6 : Restore Files
			|--------------------------------------------------------------------------
			*/

			$this->logger->log_step( 'file_restore_start' );

			try {
				$file_restore_results = $this->restore_files( $options );

				$this->stats['files_restored'] =
					$file_restore_results['statistics']['files_restored'] ?? 0;

				$this->logger->log_success(
					'Files restored',
					array(
						'count' => $this->stats['files_restored'],
					)
				);
			} catch ( \Exception $e ) {
				$this->logger->log_error( 'File restore failed: ' . $e->getMessage() );
				// Trigger rollback on file restore failure.
				$this->perform_rollback();
				throw $e;
			}

			// Phase 6: Cleanup.
			if ( $options['cleanup_after_restore'] ) {
				$this->logger->log_step( 'cleanup_start' );
				$this->cleanup();
				$this->stats['cleanup_completed'] = true;
				$this->logger->log_success( 'Cleanup completed' );
			}

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

			$this->logger->log_step( 'restore_complete', array( 'statistics' => $this->stats ) );
			$this->logger->log_success( 'Restore completed successfully' );

			return array(
				'success' => true,
				'statistics' => $this->stats,
				'log_summary' => $this->logger->get_summary(),
			);

		} catch ( \Exception $e ) {
			$this->logger->log_error( 'Restore failed: ' . $e->getMessage(), array(
				'exception' => get_class( $e ),
				'statistics' => $this->stats,
			) );

			$this->trigger_progress( 'restore_failed', array(
				'error' => $e->getMessage(),
				'statistics' => $this->stats,
			) );

			throw new RecoveryException(
				sprintf( 'Restore failed: %s', $e->getMessage() ),
				4006,
				$e
			);
		}
	}

	/**
	 * Verify backup integrity.
	 *
	 * @return void
	 * @throws RecoveryException If verification fails.
	 */
	private function verify_integrity() {
		$this->init_backup_integrity_service();

		$report = $this->backup_integrity_service->verify();

		if ( ! $report['is_valid'] ) {
			$this->logger->log_error( 'Backup integrity verification failed', array( 'report' => $report ) );
			throw new RecoveryException(
				'Backup integrity verification failed',
				4007
			);
		}

		$this->trigger_progress( 'integrity_verified', array( 'report' => $report ) );
	}

	/**
	 * Validate extraction.
	 *
	 * @return void
	 * @throws RecoveryException If validation fails.
	 */
	private function validate_extraction() {
		$this->init_restore_validator();

		$report = $this->restore_validator->validate();

		if ( ! $report['is_valid'] ) {
			$this->logger->log_error( 'Extraction validation failed', array( 'report' => $report ) );
			throw new RecoveryException(
				'Extraction validation failed',
				4008
			);
		}

		$this->trigger_progress( 'validation_passed', array( 'report' => $report ) );
	}

	/**
	 * Resolve conflicts.
	 *
	 * @return void
	 */
	private function resolve_conflicts() {
		$this->init_conflict_resolver();

		$conflicts = $this->conflict_resolver->detect_conflicts();
		$this->stats['conflicts_resolved'] = count( $conflicts );

		// Auto-resolve if strategy is not 'ask'.
		if ( $this->config['conflict_strategy'] !== 'ask' ) {
			$resolved = $this->conflict_resolver->resolve_all( $this->config['conflict_strategy'] );
			$this->logger->log_info( sprintf( 'Auto-resolved %d conflicts', $resolved ) );
		}

		$this->trigger_progress( 'conflicts_resolved', array(
			'conflicts' => $conflicts,
			'strategy' => $this->config['conflict_strategy'],
		) );
	}

	/**
	 * Fix permissions.
	 *
	 * @return void
	 */
	private function fix_permissions() {
		$this->init_permission_manager();

		$directories = array_values( crateship_content_roots() );

		foreach ( $directories as $dir ) {
			$result = $this->permission_manager->verify_writable( $dir );

			if ( ! $result['is_writable'] ) {
				$this->permission_manager->fix_writable( $dir );
				$this->stats['permissions_fixed']++;
				$this->logger->log_info( sprintf( 'Fixed permissions for: %s', $dir ) );
			}
		}

		$this->trigger_progress( 'permissions_fixed', array(
			'fixed_count' => $this->stats['permissions_fixed'],
		) );
	}

	/**
	 * Restore database.
	 *
	 * @param array $options Restore options.
	 * @return array
	 */
	private function restore_database( $options ) {

		$this->init_database_restore_manager();

		$config = array(
			'use_transactions'       => true,
			'disable_foreign_keys'   => true,
			'rollback_on_failure'    => true,
			'validate_after_import'  => true,

			// URL replacement is done DB-wide (serialization-safe) in MigrationService::finalize_import().
			'perform_search_replace' => false,

			'source_prefix'      => $options['migration_context']['source_prefix'] ?? '',
			'dest_prefix'        => $options['migration_context']['dest_prefix'] ?? '',
			'prefix_ignore_case' => ! empty( $options['migration_context']['ignore_case'] ),

			'old_path' => $options['old_path'] ?? '',
			'new_path' => $options['new_path'] ?? '',
		);

		$this->database_restore_manager->set_config( $config );

		if ( is_callable( array( $this, 'handle_database_restore_progress' ) ) ) {
			$this->database_restore_manager->set_progress_callback(
				array( $this, 'handle_database_restore_progress' )
			);
		}

		return $this->database_restore_manager->restore(
			$options['database_sql_file'],
			array()
		);
	}

	/**
	 * Restore files.
	 *
	 * @param array $options Restore options.
	 * @return array Restore results.
	 */
	private function restore_files( $options ) {
		$this->init_file_restore_service();

		$restore_options = array(
			'resume' => $options['resume'],
			'resume_session_id' => $options['resume_session_id'],
		);

		return $this->file_restore_service->restore( $restore_options );
	}

	/**
	 * Cleanup.
	 *
	 * @return void
	 */
	private function cleanup() {
		$this->init_cleanup_service();

		$this->cleanup_service->cleanup();
	}

	/**
	 * Handle file restore progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_file_restore_progress( $event, $data, $stats ) {
		$this->logger->log_info( sprintf( 'File restore: %s', $event ), $data );
		$this->trigger_progress( 'file_restore_' . $event, $data );
	}

	/**
	 * Handle database restore progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_database_restore_progress( $event, $data, $stats ) {

		$this->logger->log_info(
			sprintf( 'Database restore: %s', $event ),
			$data
		);

		$this->trigger_progress(
			'database_restore_' . $event,
			$data
		);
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
	 * Get statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Get file restore service.
	 *
	 * @return FileRestoreService
	 */
	public function get_file_restore_service() {
		$this->init_file_restore_service();
		return $this->file_restore_service;
	}

	/**
	 * Get database restore manager.
	 *
	 * @return DatabaseRestoreManager
	 */
	public function get_database_restore_manager() {

		$this->init_database_restore_manager();

		return $this->database_restore_manager;
	}

	/**
	 * Get conflict resolver.
	 *
	 * @return RestoreConflictResolver
	 */
	public function get_conflict_resolver() {
		$this->init_conflict_resolver();
		return $this->conflict_resolver;
	}

	/**
	 * Get restore validator.
	 *
	 * @return RestoreValidator
	 */
	public function get_restore_validator() {
		$this->init_restore_validator();
		return $this->restore_validator;
	}

	/**
	 * Get permission manager.
	 *
	 * @return PermissionManager
	 */
	public function get_permission_manager() {
		$this->init_permission_manager();
		return $this->permission_manager;
	}

	/**
	 * Get cleanup service.
	 *
	 * @return CleanupService
	 */
	public function get_cleanup_service() {
		$this->init_cleanup_service();
		return $this->cleanup_service;
	}

	/**
	 * Get backup integrity service.
	 *
	 * @return BackupIntegrityService
	 */
	public function get_backup_integrity_service() {
		$this->init_backup_integrity_service();
		return $this->backup_integrity_service;
	}

	/**
	 * Get rollback manager.
	 *
	 * @return RollbackManager
	 */
	public function get_rollback_manager() {
		$this->init_rollback_manager();
		return $this->rollback_manager;
	}

	/**
	 * Perform rollback.
	 *
	 * @return void
	 */
	private function perform_rollback() {
		$this->init_rollback_manager();

		$this->logger->log_step( 'rollback_start' );

		try {
			$report = $this->rollback_manager->rollback(
				array(
					'drop_created_tables' => true,
					'restore_modified_tables' => true,
					'remove_temp_data' => true,
					'keep_backups' => false,
				)
			);

			$this->logger->log_success( 'Rollback completed', array( 'report' => $report ) );
		} catch ( \Exception $e ) {
			$this->logger->log_error( 'Rollback failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Get restore logger.
	 *
	 * @return RestoreLogger
	 */
	public function get_restore_logger() {
		$this->init_logger();
		return $this->logger;
	}

	/**
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array();
	}
}
