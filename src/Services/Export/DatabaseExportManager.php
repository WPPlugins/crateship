<?php
/**
 * DatabaseExportManager
 *
 * Manages resumable database export operations.
 * Exports databases in chunks to avoid timeout issues.
 *
 * @package Crateship\Services\Export
 */

namespace Crateship\Services\Export;

use Crateship\Exceptions\ExportException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DatabaseExportManager Class
 */
class DatabaseExportManager {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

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
	 * State file path.
	 *
	 * @var string
	 */
	private $state_path;

	/**
	 * Tables to export.
	 *
	 * @var array
	 */
	private $tables = array();

	/**
	 * Excluded tables.
	 *
	 * @var array
	 */
	private $excluded_tables = array();

	/**
	 * Chunk size (rows per request).
	 *
	 * @var int
	 */
	private $chunk_size = 1000;

	/**
	 * Constructor.
	 *
	 * @param string $session_id Session ID.
	 * @param string $temp_dir Temporary directory.
	 */
	public function __construct( $session_id, $temp_dir ) {
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->session_id = $session_id;
		$this->temp_dir = $temp_dir . '/' . $session_id;
		$this->state_path = $this->temp_dir . '/db_export_state.json';

		// Ensure temp directory exists.
		if ( ! file_exists( $this->temp_dir ) ) {
			wp_mkdir_p( $this->temp_dir );
		}
	}

	/**
	 * Set tables to export.
	 *
	 * @param array $tables Table names.
	 * @return void
	 */
	public function set_tables( $tables ) {
		$this->tables = $tables;
	}

	/**
	 * Set excluded tables.
	 *
	 * @param array $tables Table names to exclude.
	 * @return void
	 */
	public function set_excluded_tables( $tables ) {
		$this->excluded_tables = $tables;
	}

	/**
	 * Set chunk size.
	 *
	 * @param int $size Rows per chunk.
	 * @return void
	 */
	public function set_chunk_size( $size ) {
		// Use constant if not provided or zero.
		if ( $size === null || $size === 0 ) {
			$size = defined( 'CRATESHIP_DB_ROW_CHUNK_SIZE' ) ? CRATESHIP_DB_ROW_CHUNK_SIZE : 1000;
		}
		$this->chunk_size = max( 100, min( 10000, (int) $size ) );
	}

	/**
	 * Start database export.
	 *
	 * @return array Initial state.
	 */
	public function start_export() {
		
		// Get tables to export.
		$tables = $this->get_tables_to_export();
		$table_list = array();

		foreach ( $tables as $table ) {
			$row_count = $this->wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
			$table_list[] = array(
				'name' => $table,
				'row_count' => (int) $row_count,
				'exported_rows' => 0,
				'is_complete' => false,
			);
		}

		// Initialize state.
		// Store schema and data in separate files to avoid large state files.
		$state = array(
			'tables' => $table_list,
			'current_table_index' => 0,
			'current_row_offset' => 0,
			'total_rows' => array_sum( array_column( $table_list, 'row_count' ) ),
			'exported_rows' => 0,
			'is_started' => true,
			'is_complete' => false,
			'schema_file' => $this->temp_dir . '/db_schema.json',
			'data_file' => $this->temp_dir . '/db_data.jsonl',
			'sql_file' => $this->temp_dir . '/database.sql',
		);

		// Initialize empty data files.
		file_put_contents( $state['schema_file'], json_encode( array() ) );
		file_put_contents( $state['data_file'], '' );
		file_put_contents( $state['sql_file'], '' );
		
		crateship_debug_log( '[Crateship] DatabaseExportManager::start_export() - SQL file path: ' . $state['sql_file'] );

		$this->save_state( $state );

		return array(
			'total_tables' => count( $table_list ),
			'total_rows' => $state['total_rows'],
			'exported_rows' => 0,
			'is_complete' => false,
		);
	}

	/**
	 * Continue database export.
	 *
	 * @return array Progress state.
	 */
	public function continue_export() {
		$start_time = microtime( true );
		$start_memory = memory_get_usage( true );

		$state = $this->load_state();

		if ( ! $state || ! $state['is_started'] ) {
			throw new ExportException( 'Database export not started.', 2003 );
		}

		if ( $state['is_complete'] ) {
			return array(
				'total_tables' => count( $state['tables'] ),
				'total_rows' => $state['total_rows'],
				'exported_rows' => $state['exported_rows'],
				'is_complete' => true,
			);
		}

		$tables = $state['tables'];
		$current_table_index = $state['current_table_index'];
		$exported_rows = $state['exported_rows'];

		// Process tables until chunk limit reached.
		$processed_this_request = 0;

		while ( $current_table_index < count( $tables ) && $processed_this_request < $this->chunk_size ) {
			$table = $tables[ $current_table_index ];

			if ( ! $table['is_complete'] ) {
				// Export schema if not done.
				$schema = $this->export_schema( $table['name'] );
				$current_schema = json_decode( file_get_contents( $state['schema_file'] ), true );
				$current_schema[ $table['name'] ] = $schema;
				file_put_contents( $state['schema_file'], json_encode( $current_schema ) );
				
				// Append schema to SQL file (only once per table)
				if ( $table['exported_rows'] === 0 ) {
					$this->append_schema_to_sql( $table['name'], $schema );
				}

				// Export data chunk.
				$chunk_result = $this->export_data_chunk(
					$table['name'],
					$table['exported_rows'],
					$this->chunk_size
				);

				// Append data chunk to data file.
				$data_entry = array(
					'table' => $table['name'],
					'rows' => $chunk_result['rows'],
					'offset' => $chunk_result['offset'],
					'count' => $chunk_result['count'],
				);
				file_put_contents( $state['data_file'], json_encode( $data_entry ) . "\n", FILE_APPEND );
				
				// Append data to SQL file
				$this->append_data_to_sql( $table['name'], $chunk_result['rows'] );
				
				$table['exported_rows'] += count( $chunk_result['rows'] );
				$exported_rows += count( $chunk_result['rows'] );
				$processed_this_request += count( $chunk_result['rows'] );

				// Check if table complete.
				if ( $table['exported_rows'] >= $table['row_count'] ) {
					$table['is_complete'] = true;
				}

				$tables[ $current_table_index ] = $table;
			}

			// Move to next table if current is complete.
			if ( $table['is_complete'] ) {
				$current_table_index++;
			}
		}

		// Update state.
		$state['tables'] = $tables;
		$state['current_table_index'] = $current_table_index;
		$state['exported_rows'] = $exported_rows;
		$state['is_complete'] = ( $current_table_index >= count( $tables ) );

		$this->save_state( $state );

		// Log performance data.
		$chunk_execution_time = round( microtime( true ) - $start_time, 3 );
		$memory_usage = memory_get_usage( true );
		$memory_delta = $memory_usage - $start_memory;

		crateship_log_performance( array(
			'phase' => 'database',
			'rows_processed' => $processed_this_request,
			'chunk_execution_time' => $chunk_execution_time,
			'memory_usage' => $memory_usage,
			'memory_delta' => $memory_delta,
			'exported_rows' => $exported_rows,
			'total_rows' => $state['total_rows'],
		) );

		return array(
			'total_tables' => count( $tables ),
			'total_rows' => $state['total_rows'],
			'exported_rows' => $exported_rows,
			'is_complete' => $state['is_complete'],
		);
	}

	/**
	 * Finish database export.
	 *
	 * The real, executable SQL (DROP TABLE / CREATE TABLE / INSERT INTO
	 * statements) was already built incrementally throughout the export by
	 * append_schema_to_sql() and append_data_to_sql(), which wrote it to
	 * $state['sql_file']. This method's job is simply to hand that finished
	 * file off as the archive's database.sql — NOT to rebuild the output
	 * from the separate JSON-based schema_file/data_file staging files
	 * (those exist only to track resumable chunked-export progress).
	 *
	 * @param string $output_file Output file path.
	 * @return array Final results.
	 */
	public function finish_export( $output_file ) {
		$state = $this->load_state();

		if ( ! $state ) {
			throw new ExportException( 'Database export state not found.', 2003 );
		}

		if ( empty( $state['sql_file'] ) || ! file_exists( $state['sql_file'] ) ) {
			throw new ExportException( 'Database SQL file not found. The export may not have completed correctly.', 2004 );
		}

		if ( ! is_readable( $state['sql_file'] ) || filesize( $state['sql_file'] ) === 0 ) {
			throw new ExportException( 'Database SQL file is empty or unreadable.', 2005 );
		}

		// Move (or copy, if the state file needs to persist for cleanup)
		// the already-complete SQL dump to the requested output path.
		if ( $state['sql_file'] !== $output_file ) {
			if ( ! copy( $state['sql_file'], $output_file ) ) {
				throw new ExportException( 'Failed to write database SQL export to output file.', 2006 );
			}
		}

		// Keep database export state files until the complete migration finishes.
		// Cleanup is handled by DatabaseExportManager::cleanup() after successful export.

		return array(
			'tables' => count( $state['tables'] ),
			'rows' => $state['exported_rows'],
			'file' => $output_file,
		);
	}

	/**
	 * Get tables to export.
	 *
	 * @return array Table names.
	 */
	private function get_tables_to_export() {
		if ( ! empty( $this->tables ) ) {
			return $this->tables;
		}

		// Only this site's tables (exact $wpdb->prefix match); other apps' tables sharing the DB are skipped.
		$tables = \Crateship\Services\Migration\SafeDbDump::get_prefixed_tables( $this->wpdb->prefix );

		// Filter excluded tables.
		if ( ! empty( $this->excluded_tables ) ) {
			$tables = array_diff( $tables, $this->excluded_tables );
		}

		return $tables;
	}

	/**
	 * Export table schema.
	 *
	 * @param string $table Table name.
	 * @return string Schema.
	 */
	private function export_schema( $table ) {
		$schema = array();

		// Get table structure.
		$create_table = $this->wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_A );

		if ( ! $create_table || ! isset( $create_table['Create Table'] ) ) {
			throw new ExportException( sprintf( 'Failed to get schema for table: %s', $table ), 2003 );
		}

		$schema['create_table'] = $create_table['Create Table'];

		// Get table indexes.
		$indexes = $this->wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		$schema['indexes'] = $indexes;

		// Get table status.
		$status = $this->wpdb->get_row( "SHOW TABLE STATUS LIKE '{$table}'", ARRAY_A );
		if ( $status ) {
			$schema['status'] = array(
				'engine' => $status['Engine'],
				'charset' => $status['Collation'],
				'rows' => $status['Rows'],
				'data_length' => $status['Data_length'],
				'index_length' => $status['Index_length'],
			);
		}

		return $schema;
	}

	/**
	 * Convert schema to SQL and append to SQL file.
	 *
	 * @param string $table Table name.
	 * @param array  $schema Schema data.
	 * @return void
	 */
	private function append_schema_to_sql( $table, $schema ) {
		
		$state = $this->load_state();
		$sql_file = $state['sql_file'];
		
		
		$sql = "--\n-- Table structure for table `{$table}`\n--\n";
		$sql .= "DROP TABLE IF EXISTS `{$table}`;\n";
		$sql .= $schema['create_table'] . ";\n\n";
		
		file_put_contents( $sql_file, $sql, FILE_APPEND );
	}

	/**
	 * Convert data chunk to SQL and append to SQL file.
	 *
	 * @param string $table Table name.
	 * @param array  $rows Data rows.
	 * @return void
	 */
	private function append_data_to_sql( $table, $rows ) {
		
		if ( empty( $rows ) ) {
			return;
		}
		
		$state = $this->load_state();
		$sql_file = $state['sql_file'];
		
		
		$sql = "--\n-- Dumping data for table `{$table}`\n--\n";
		
		// Get column names from first row
		$columns = array_keys( $rows[0] );
		$column_list = '`' . implode( '`, `', $columns ) . '`';
		
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $row as $value ) {
				if ( $value === null ) {
					$values[] = 'NULL';
				} elseif ( is_numeric( $value ) ) {
					$values[] = $value;
				} else {
					$values[] = "'" . $this->wpdb->escape( $value ) . "'";
				}
			}
			$sql .= "INSERT INTO `{$table}` ({$column_list}) VALUES (" . implode( ', ', $values ) . ");\n";
		}
		
		$sql .= "\n";
		file_put_contents( $sql_file, $sql, FILE_APPEND );
	}

	/**
	 * Export data chunk.
	 *
	 * @param string $table Table name.
	 * @param int    $offset Row offset.
	 * @param int    $limit Row limit.
	 * @return array Chunk data.
	 */
	private function export_data_chunk( $table, $offset, $limit ) {
		$query = $this->wpdb->prepare(
			"SELECT * FROM `{$table}` LIMIT %d OFFSET %d",
			$limit,
			$offset
		);

		crateship_debug_log( '[DB EXPORT CHUNK] Query: ' . $query );
		crateship_debug_log( '[DB EXPORT CHUNK] Table: ' . $table . ', Offset: ' . $offset . ', Limit: ' . $limit );

		$rows = $this->wpdb->get_results( $query, ARRAY_A );

		crateship_debug_log( '[DB EXPORT CHUNK] Rows returned: ' . count( $rows ) );
		crateship_debug_log( '[DB EXPORT CHUNK] Last error: ' . $this->wpdb->last_error );

		if ( $this->wpdb->last_error ) {
			crateship_debug_log( '[DB EXPORT CHUNK] ERROR: ' . $this->wpdb->last_error );
		}

		return array(
			'rows' => $rows,
			'offset' => $offset,
			'count' => count( $rows ),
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
	 * Cleanup export files.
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
