<?php
/**
 * DatabaseImporter
 *
 * Executes parsed SQL statements with batch processing and error recovery.
 *
 * @package Crateship\Services\Import
 */

namespace Crateship\Services\Import;

use Crateship\Exceptions\ImportException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DatabaseImporter Class
 */
class DatabaseImporter {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Batch size for INSERT statements.
	 *
	 * @var int
	 */
	private $batch_size = 100;

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Import statistics.
	 *
	 * @var array
	 */
	private $stats = array(
		'total_statements'    => 0,
		'executed_statements' => 0,
		'skipped_statements'  => 0,
		'failed_statements'   => 0,
		'recovered_errors'    => 0,
		'tables_created'      => 0,
		'rows_inserted'       => 0,
		'start_time'          => 0,
		'end_time'            => 0,
	);

	/**
	 * Failed statements log.
	 *
	 * @var array
	 */
	private $failed_statements = array();

	/**
	 * Recoverable error patterns (regex).
	 *
	 * Written as regexes (not plain substrings) because MySQL's real error
	 * wording places the offending identifier in the middle of the phrase
	 * — e.g. "Table 'wp_options' already exists" — so a literal substring
	 * check for "table already exists" would never match.
	 *
	 * @var array
	 */
	private $recoverable_errors = array(
		'/duplicate entry/i',
		'/table .* already exists/i',
		'/unknown table/i',
		'/duplicate column name/i',
		'/duplicate key name/i',
	);

	/**
	 * Stop on error flag.
	 *
	 * @var bool
	 */
	private $stop_on_error = false;

	/**
	 * Dry run flag.
	 *
	 * @var bool
	 */
	private $dry_run = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->stats['start_time'] = microtime( true );
	}

	/**
	 * Set batch size.
	 *
	 * @param int $size Batch size.
	 * @return void
	 */
	public function set_batch_size( $size ) {
		$this->batch_size = max( 1, intval( $size ) );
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
	 * Set stop on error.
	 *
	 * @param bool $stop Whether to stop on error.
	 * @return void
	 */
	public function set_stop_on_error( $stop ) {
		$this->stop_on_error = (bool) $stop;
	}

	/**
	 * Set dry run.
	 *
	 * @param bool $dry_run Whether to run in dry run mode.
	 * @return void
	 */
	public function set_dry_run( $dry_run ) {
		$this->dry_run = (bool) $dry_run;
	}

	/**
	 * Import SQL statements.
	 *
	 * @param \Generator $statements SQL statements generator.
	 * @return array Import results.
	 * @throws ImportException If critical error occurs.
	 */
	public function import( $statements ) {
		// Initialize statistics.
		$this->stats = array(
			'total_statements' => 0,
			'executed_statements' => 0,
			'skipped_statements' => 0,
			'failed_statements' => 0,
			'recovered_errors' => 0,
			'tables_created' => 0,
			'rows_inserted' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		$this->failed_statements = array();

		// Trigger progress callback.
		$this->trigger_progress( 'import_start', array(
			'batch_size' => $this->batch_size,
		) );

		try {
			// Process statements.
			foreach ( $statements as $statement ) {
				$this->stats['total_statements']++;
				$this->process_statement( $statement );
			}

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

			// Trigger progress callback.
			$this->trigger_progress( 'import_complete', array(
				'statistics' => $this->stats,
			) );

			return array(
				'success' => true,
				'statistics' => $this->stats,
				'failed_statements' => $this->failed_statements,
			);

		} catch ( ImportException $e ) {
			// Trigger progress callback.
			$this->trigger_progress( 'import_failed', array(
				'error' => $e->getMessage(),
				'statistics' => $this->stats,
			) );

			throw $e;
		}
	}

	/**
	 * Process single statement.
	 *
	 * Public because DatabaseRestoreManager drives statement-by-statement
	 * execution externally (for rollback tracking and search/replace)
	 * rather than only via import().
	 *
	 * @param object|string $statement Statement object or raw SQL.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	public function process_statement( $statement ) {
		// Handle raw SQL strings.
		if ( is_string( $statement ) ) {
			$this->execute_raw_sql( $statement );
			return;
		}

		// Handle parsed statement objects.
		if ( ! is_object( $statement ) ) {
			$this->stats['skipped_statements']++;
			return;
		}

		$type = isset( $statement->type ) ? $statement->type : '';

		switch ( $type ) {
			case 'DROP_TABLE':
				$this->execute_drop_table( $statement );
				break;
			case 'CREATE_TABLE':
				$this->execute_create_table( $statement );
				break;
			case 'INSERT':
				$this->execute_insert( $statement );
				break;
			case 'ALTER_TABLE':
				$this->execute_alter_table( $statement );
				break;
			case 'LOCK_TABLES':
				$this->execute_lock_tables( $statement );
				break;
			case 'UNLOCK_TABLES':
				$this->execute_unlock_tables( $statement );
				break;
			default:
				$this->stats['skipped_statements']++;
				break;
		}
	}

	/**
	 * Execute raw SQL.
	 *
	 * @param string $sql SQL statement.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_raw_sql( $sql ) {
		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
			}

		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Execute DROP TABLE statement.
	 *
	 * @param object $statement Statement object.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_drop_table( $statement ) {
		$sql = $statement->raw;

		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
			}
		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Execute CREATE TABLE statement.
	 *
	 * @param object $statement Statement object.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_create_table( $statement ) {
		$sql = $statement->raw;

		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			$this->stats['tables_created']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
				$this->stats['tables_created']++;
			}

		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Execute INSERT statement.
	 *
	 * @param object $statement Statement object.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_insert( $statement ) {
		$sql = $statement->raw;

		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			$this->stats['rows_inserted']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
				$this->stats['rows_inserted'] += $result;
			}

		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Execute ALTER TABLE statement.
	 *
	 * @param object $statement Statement object.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_alter_table( $statement ) {
		$sql = $statement->raw;

		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
			}

		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Execute LOCK TABLES statement.
	 *
	 * @param object $statement Statement object.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_lock_tables( $statement ) {
		$sql = $statement->raw;

		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
			}

		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Execute UNLOCK TABLES statement.
	 *
	 * @param object $statement Statement object.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function execute_unlock_tables( $statement ) {
		$sql = $statement->raw;

		if ( $this->dry_run ) {
			$this->stats['executed_statements']++;
			return;
		}

		try {
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->handle_execution_error( $sql, $error );
			} else {
				$this->stats['executed_statements']++;
			}

		} catch ( \Exception $e ) {
			$this->handle_execution_error( $sql, $e->getMessage() );
		}
	}

	/**
	 * Handle execution error.
	 *
	 * @param string $sql SQL statement.
	 * @param string $error Error message.
	 * @return void
	 * @throws ImportException If critical error occurs.
	 */
	private function handle_execution_error( $sql, $error ) {
		$is_recoverable = false;
		foreach ( $this->recoverable_errors as $pattern ) {
			if ( preg_match( $pattern, $error ) ) {
				$is_recoverable = true;
				break;
			}
		}

		// Log failed statement.
		$this->failed_statements[] = array(
			'sql' => $sql,
			'error' => $error,
			'recoverable' => $is_recoverable,
		);

		if ( $is_recoverable ) {
			// Continue execution.
			$this->stats['recovered_errors']++;
			$this->stats['skipped_statements']++;

			// Log warning.
			crateship_log_warning( sprintf( 'Recoverable error during import: %s', $error ) );

			// Trigger progress callback.
			$this->trigger_progress( 'statement_recovered', array(
				'sql' => substr( $sql, 0, 200 ),
				'error' => $error,
			) );

		} else {
			// Critical error.
			$this->stats['failed_statements']++;

			// Log error.
			crateship_log_error( sprintf( 'Critical error during import: %s', $error ) );

			// Trigger progress callback.
			$this->trigger_progress( 'statement_failed', array(
				'sql' => substr( $sql, 0, 200 ),
				'error' => $error,
			) );

			if ( $this->stop_on_error ) {
				throw new ImportException(
					sprintf( 'Database import failed: %s', $error ),
					3004
				);
			}
		}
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
	 * Get failed statements.
	 *
	 * @return array Failed statements.
	 */
	public function get_failed_statements() {
		return $this->failed_statements;
	}

	/**
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array();
		$this->failed_statements = array();
	}

	/**
	 * Set recoverable errors.
	 *
	 * @param array $errors Recoverable error patterns.
	 * @return void
	 */
	public function set_recoverable_errors( $errors ) {
		$this->recoverable_errors = $errors;
	}

	/**
	 * Add recoverable error pattern.
	 *
	 * @param string $pattern Error pattern.
	 * @return void
	 */
	public function add_recoverable_error( $pattern ) {
		$this->recoverable_errors[] = strtolower( $pattern );
	}

	/**
	 * Check if table exists.
	 *
	 * @param string $table_name Table name.
	 * @return bool True if exists.
	 */
	public function table_exists( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;
		$query = $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name );
		return $this->wpdb->get_var( $query ) === $table_name;
	}

	/**
	 * Get table row count.
	 *
	 * @param string $table_name Table name.
	 * @return int Row count.
	 */
	public function get_table_row_count( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;
		$query = $this->wpdb->prepare( 'SELECT COUNT(*) FROM %s', $table_name );
		return (int) $this->wpdb->get_var( $query );
	}

	/**
	 * Get WordPress database instance.
	 *
	 * @return \wpdb
	 */
	public function get_wpdb() {
		return $this->wpdb;
	}
}
