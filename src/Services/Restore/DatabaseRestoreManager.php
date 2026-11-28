<?php
/**
 * DatabaseRestoreManager
 *
 * Coordinates database restore operations.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

use Crateship\Services\Import\SqlFileReader;
use Crateship\Services\Import\SqlParser;
use Crateship\Services\Import\DatabaseImporter;
use Crateship\Services\Import\TransactionManager;
use Crateship\Services\Import\ForeignKeyManager;
use Crateship\Services\Import\SerializedSearchReplaceService;
use Crateship\Services\Import\DatabaseValidator;
use Crateship\Exceptions\ImportException;
use Crateship\Exceptions\RecoveryException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DatabaseRestoreManager Class
 */
class DatabaseRestoreManager {

	/**
	 * SQL file reader.
	 *
	 * @var SqlFileReader
	 */
	private $sql_reader;

	/**
	 * SQL parser.
	 *
	 * @var SqlParser
	 */
	private $sql_parser;

	/**
	 * Database importer.
	 *
	 * @var DatabaseImporter
	 */
	private $database_importer;

	/**
	 * Transaction manager.
	 *
	 * @var TransactionManager
	 */
	private $transaction_manager;

	/**
	 * Foreign key manager.
	 *
	 * @var ForeignKeyManager
	 */
	private $foreign_key_manager;

	/**
	 * Search replace service.
	 *
	 * @var SerializedSearchReplaceService
	 */
	private $search_replace_service;

	/**
	 * Database validator.
	 *
	 * @var DatabaseValidator
	 */
	private $database_validator;

	/**
	 * Rollback manager.
	 *
	 * @var RollbackManager
	 */
	private $rollback_manager;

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
			'use_transactions' => true,
			'disable_foreign_keys' => true,
			'batch_size' => 100,
			'stop_on_error' => false,
			'dry_run' => false,
			'perform_search_replace' => false,
			'old_url' => '',
			'new_url' => '',
			'old_path' => '',
			'new_path' => '',
			'source_prefix' => '',
			'dest_prefix' => '',
			'prefix_ignore_case' => false,
			'validate_after_import' => true,
			'rollback_on_failure' => true,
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
	 * Initialize SQL reader.
	 *
	 * @return void
	 */
	private function init_sql_reader( $file_path = null ) {
		if ( ! $this->sql_reader ) {
			if ( null === $file_path ) {
				// Reader requires a file path; nothing to initialize yet.
				return;
			}
			$this->sql_reader = new SqlFileReader( $file_path );
		}
	}

	/**
	 * Initialize SQL parser.
	 *
	 * @return void
	 */
	private function init_sql_parser() {
		if ( ! $this->sql_parser ) {
			$this->sql_parser = new SqlParser();
		}
	}

	/**
	 * Initialize database importer.
	 *
	 * @return void
	 */
	private function init_database_importer() {
		if ( ! $this->database_importer ) {
			$this->database_importer = new DatabaseImporter();
			$this->database_importer->set_batch_size( $this->config['batch_size'] );
			$this->database_importer->set_stop_on_error( $this->config['stop_on_error'] );
			$this->database_importer->set_dry_run( $this->config['dry_run'] );
			$this->database_importer->set_progress_callback( array( $this, 'handle_importer_progress' ) );
		}
	}

	/**
	 * Initialize transaction manager.
	 *
	 * @return void
	 */
	private function init_transaction_manager() {
		if ( ! $this->transaction_manager ) {
			$this->transaction_manager = new TransactionManager();
		}
	}

	/**
	 * Initialize foreign key manager.
	 *
	 * @return void
	 */
	private function init_foreign_key_manager() {
		if ( ! $this->foreign_key_manager ) {
			$this->foreign_key_manager = new ForeignKeyManager();
		}
	}

	/**
	 * Initialize search replace service.
	 *
	 * @return void
	 */
	private function init_search_replace_service() {
		if ( ! $this->search_replace_service ) {
			$this->search_replace_service = new SerializedSearchReplaceService();
		}
	}

	/**
	 * Initialize database validator.
	 *
	 * @return void
	 */
	private function init_database_validator() {
		if ( ! $this->database_validator ) {
			$this->database_validator = new DatabaseValidator();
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
	 * Execute database restore.
	 *
	 * @param string $sql_file_path Path to SQL file.
	 * @param array  $expected_data Expected data for validation.
	 * @return array Restore results.
	 * @throws ImportException If restore fails.
	 * @throws RecoveryException If rollback fails.
	 */
	public function restore( $sql_file_path, $expected_data = array() ) {
		// Initialize statistics.
		$this->stats = array(
			'statements_read' => 0,
			'statements_parsed' => 0,
			'statements_executed' => 0,
			'statements_replaced' => 0,
			'tables_created' => 0,
			'rows_inserted' => 0,
			'errors' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		$this->trigger_progress( 'restore_start', array(
			'sql_file' => $sql_file_path,
			'config' => $this->config,
		) );

		try {
			// Initialize services.
			$this->init_sql_reader( $sql_file_path );
			$this->init_sql_parser();
			$this->init_database_importer();
			$this->init_transaction_manager();
			$this->init_foreign_key_manager();
			$this->init_rollback_manager();

			// Disable foreign key checks if configured.
			if ( $this->config['disable_foreign_keys'] ) {
				$this->foreign_key_manager->disable_checks();
				$this->trigger_progress( 'foreign_keys_disabled', array() );
			}

			// Begin transaction if configured.
			if ( $this->config['use_transactions'] ) {
				$this->transaction_manager->begin();
				$this->trigger_progress( 'transaction_started', array() );
			}

			// Read SQL file (reader already initialized above with the file path).
			$statements = $this->sql_reader->get_statements();

			// Process statements.
			foreach ( $statements as $statement ) {
				$this->stats['statements_read']++;

				// Rename the table prefix (CREATE/INSERT/ALTER/LOCK/DROP) before parsing.
				if ( is_string( $statement ) && '' !== $this->config['source_prefix'] && $this->config['source_prefix'] !== $this->config['dest_prefix'] ) {
					$statement = \Crateship\Services\Migration\PrefixRewriter::rewrite_statement(
						$statement,
						$this->config['source_prefix'],
						$this->config['dest_prefix'],
						! empty( $this->config['prefix_ignore_case'] )
					);
				}

				// Parse statement.
				$parsed = $this->sql_parser->parse( $statement );
				$this->stats['statements_parsed']++;

				// Apply search/replace if configured.
				if ( $this->config['perform_search_replace'] ) {
					$parsed = $this->apply_search_replace( $parsed );
				}

				// Execute statement.
				$this->execute_statement( $parsed );
			}

			// Commit transaction if configured.
			if ( $this->config['use_transactions'] ) {
				$this->transaction_manager->commit();
				$this->trigger_progress( 'transaction_committed', array() );
			}

			// Re-enable foreign key checks.
			if ( $this->config['disable_foreign_keys'] ) {
				$this->foreign_key_manager->enable_checks();
				$this->trigger_progress( 'foreign_keys_enabled', array() );
			}

			// Validate import if configured.
			if ( $this->config['validate_after_import'] ) {
				$this->validate_import( $expected_data );
			}

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

			// Trigger progress callback.
			$this->trigger_progress( 'restore_complete', array(
				'statistics' => $this->stats,
			) );

			return array(
				'success' => true,
				'statistics' => $this->stats,
			);

		} catch ( \Exception $e ) {
			// Rollback on failure.
			if ( $this->config['rollback_on_failure'] ) {
				$this->rollback_on_failure();
			}

			// Re-enable foreign key checks.
			if ( $this->config['disable_foreign_keys'] ) {
				// Defensively ensure the manager exists — the failure may have
				// happened before init_foreign_key_manager() ever ran.
				$this->init_foreign_key_manager();
				$this->foreign_key_manager->enable_checks();
			}

			// Trigger progress callback.
			$this->trigger_progress( 'restore_failed', array(
				'error' => $e->getMessage(),
				'statistics' => $this->stats,
			) );

			throw $e;
		}
	}

	/**
	 * Apply search and replace to parsed statement.
	 *
	 * @param object|string $parsed Parsed statement.
	 * @return object|string Modified statement.
	 */
	private function apply_search_replace( $parsed ) {
		$this->init_search_replace_service();

		if ( ! empty( $this->config['old_url'] ) && ! empty( $this->config['new_url'] ) ) {
			$parsed = $this->search_replace_service->replace_urls(
				$parsed,
				$this->config['old_url'],
				$this->config['new_url']
			);
			$this->stats['statements_replaced']++;
		}

		if ( ! empty( $this->config['old_path'] ) && ! empty( $this->config['new_path'] ) ) {
			$parsed = $this->search_replace_service->replace_paths(
				$parsed,
				$this->config['old_path'],
				$this->config['new_path']
			);
			$this->stats['statements_replaced']++;
		}

		return $parsed;
	}

	/**
	 * Execute statement.
	 *
	 * @param object|string $statement Statement to execute.
	 * @return void
	 */
	private function execute_statement( $statement ) {
		// Track table creation for rollback.
		if ( is_object( $statement ) && isset( $statement->type ) ) {
			if ( $statement->type === 'CREATE_TABLE' && isset( $statement->table_name ) ) {
				$this->rollback_manager->register_created_table( $statement->table_name );
			}
		}

		// Execute via importer.
		$importer_stats = $this->database_importer->get_statistics();
		$before_count = $importer_stats['executed_statements'] ?? 0;

		$this->database_importer->process_statement( $statement );

		$importer_stats = $this->database_importer->get_statistics();
		$after_count = $importer_stats['executed_statements'] ?? 0;

		if ( $after_count > $before_count ) {
			$this->stats['statements_executed']++;
		}

		// Update statistics.
		$this->stats['tables_created'] = $importer_stats['tables_created'] ?? 0;
		$this->stats['rows_inserted'] = $importer_stats['rows_inserted'] ?? 0;
		$this->stats['errors'] = intval( $importer_stats['failed_statements'] ?? 0 );
	}

	/**
	 * Validate import.
	 *
	 * @param array $expected_data Expected data.
	 * @return void
	 * @throws ImportException If validation fails.
	 */
	private function validate_import( $expected_data ) {
		$this->init_database_validator();

		// Set expected data.
		if ( isset( $expected_data['tables'] ) ) {
			$this->database_validator->set_expected_tables( $expected_data['tables'] );
		}

		if ( isset( $expected_data['row_counts'] ) ) {
			$this->database_validator->set_expected_row_counts( $expected_data['row_counts'] );
		}

		// Run validation.
		$report = $this->database_validator->validate();

		$this->trigger_progress( 'validation_complete', array(
			'report' => $report,
		) );

		if ( ! $report['is_valid'] ) {
			throw new ImportException(
				sprintf( 'Database validation failed: %d issues found', $report['summary']['structure_issues_count'] + $report['summary']['row_count_mismatches_count'] ),
				3010
			);
		}
	}

	/**
	 * Rollback on failure.
	 *
	 * @return void
	 * @throws RecoveryException If rollback fails.
	 */
	private function rollback_on_failure() {
		$this->trigger_progress( 'rollback_started', array() );

		try {
			// Defensively ensure these services exist — the original failure
			// may have occurred before init_transaction_manager() /
			// init_rollback_manager() ran (e.g. the SQL file itself could not
			// be opened), in which case these properties are still null.
			$this->init_transaction_manager();
			$this->init_rollback_manager();

			// Rollback transaction if active.
			if ( $this->config['use_transactions'] && $this->transaction_manager->in_transaction() ) {
				$this->transaction_manager->rollback();
			}

			// Execute rollback manager.
			$report = $this->rollback_manager->rollback();

			$this->trigger_progress( 'rollback_complete', array(
				'report' => $report,
			) );

		} catch ( \Exception $e ) {
			$this->trigger_progress( 'rollback_failed', array(
				'error' => $e->getMessage(),
			) );

			throw new RecoveryException(
				sprintf( 'Rollback failed: %s', $e->getMessage() ),
				4002,
				$e
			);
		}
	}

	/**
	 * Handle importer progress.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @param array  $stats Statistics.
	 * @return void
	 */
	public function handle_importer_progress( $event, $data, $stats ) {
		$this->trigger_progress( 'importer_' . $event, $data );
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
	 * Get SQL reader.
	 *
	 * @return SqlFileReader
	 */
	public function get_sql_reader() {
		return $this->sql_reader;
	}

	/**
	 * Get SQL parser.
	 *
	 * @return SqlParser
	 */
	public function get_sql_parser() {
		$this->init_sql_parser();
		return $this->sql_parser;
	}

	/**
	 * Get database importer.
	 *
	 * @return DatabaseImporter
	 */
	public function get_database_importer() {
		$this->init_database_importer();
		return $this->database_importer;
	}

	/**
	 * Get transaction manager.
	 *
	 * @return TransactionManager
	 */
	public function get_transaction_manager() {
		$this->init_transaction_manager();
		return $this->transaction_manager;
	}

	/**
	 * Get foreign key manager.
	 *
	 * @return ForeignKeyManager
	 */
	public function get_foreign_key_manager() {
		$this->init_foreign_key_manager();
		return $this->foreign_key_manager;
	}

	/**
	 * Get search replace service.
	 *
	 * @return SerializedSearchReplaceService
	 */
	public function get_search_replace_service() {
		$this->init_search_replace_service();
		return $this->search_replace_service;
	}

	/**
	 * Get database validator.
	 *
	 * @return DatabaseValidator
	 */
	public function get_database_validator() {
		$this->init_database_validator();
		return $this->database_validator;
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
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array();
	}
}
