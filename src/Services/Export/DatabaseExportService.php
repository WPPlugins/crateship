<?php
/**
 * DatabaseExportService
 *
 * Exports WordPress database with schema and data.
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
 * DatabaseExportService Class
 */
class DatabaseExportService {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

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
	 * Chunk size for data export.
	 *
	 * @var int
	 */
	private $chunk_size = 100;

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Export statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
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
	 * @param int $size Chunk size.
	 * @return void
	 */
	public function set_chunk_size( $size ) {
		$this->chunk = max( 1, intval( $size ) );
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
	 * Export database.
	 *
	 * @param array $options Export options.
	 * @return array Export results.
	 * @throws ExportException If export fails.
	 */
	public function export( $options = array() ) {
		$defaults = array(
			'include_schema' => true,
			'include_data' => true,
			'tables' => array(),
			'excluded_tables' => array(),
			'chunk_size' => 100,
		);

		$options = wp_parse_args( $options, $defaults );

		// Override with class settings if provided.
		if ( ! empty( $this->tables ) ) {
			$options['tables'] = $this->tables;
		}
		if ( ! empty( $this->excluded_tables ) ) {
			$options['excluded_tables'] = $this->excluded_tables;
		}
		if ( $this->chunk_size > 0 ) {
			$options['chunk_size'] = $this->chunk_size;
		}

		// Initialize statistics.
		$this->stats = array(
			'total_tables' => 0,
			'exported_tables' => 0,
			'total_rows' => 0,
			'exported_rows' => 0,
			'total_size' => 0,
			'schema_size' => 0,
			'data_size' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		// Get tables to export.
		$tables = $this->get_tables_to_export( $options['tables'], $options['excluded_tables'] );
		$this->stats['total_tables'] = count( $tables );

		if ( empty( $tables ) ) {
			throw new ExportException( 'No tables found to export.', 2003 );
		}

		// Export each table.
		$export_data = array(
			'schema' => array(),
			'data' => array(),
		);

		foreach ( $tables as $table ) {
			$this->export_table( $table, $options, $export_data );
		}

		// Finalize statistics.
		$this->stats['end_time'] = microtime( true );
		$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

		return array(
			'success' => true,
			'statistics' => $this->stats,
			'export' => $export_data,
		);
	}

	/**
	 * Export single table.
	 *
	 * @param string $table Table name.
	 * @param array  $options Export options.
	 * @param array  $export_data Export data array.
	 * @return void
	 */
	private function export_table( $table, $options, &$export_data ) {
		// Export schema if requested.
		if ( $options['include_schema'] ) {
			$schema = $this->export_schema( $table );
			$export_data['schema'][ $table ] = $schema;
			$this->stats['schema_size'] += strlen( $schema );
		}

		// Export data if requested.
		if ( $options['include_data'] ) {
			$data = $this->export_data( $table, $options['chunk_size'] );
			$export_data['data'][ $table ] = $data;
			$this->stats['data_size'] += strlen( json_encode( $data ) );
		}

		$this->stats['exported_tables']++;

		// Trigger progress callback.
		$this->trigger_progress( 'table_complete', array(
			'table' => $table,
			'progress' => ( $this->stats['exported_tables'] / $this->stats['total_tables'] ) * 100,
		) );
	}

	/**
	 * Export table schema.
	 *
	 * @param string $table Table name.
	 * @return string SQL schema.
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

		return json_encode( $schema );
	}

	/**
	 * Export table data with chunking.
	 *
	 * @param string $table Table name.
	 * @param int    $chunk_size Chunk size.
	 * @return array Exported data.
	 */
	private function export_data( $table, $chunk_size ) {
		$data = array();
		$offset = 0;
		$total_rows = 0;

		// Get total row count.
		$row_count = $this->wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		$this->stats['total_rows'] += $row_count;

		// Export in chunks.
		while ( true ) {
			$query = $this->wpdb->prepare(
				"SELECT * FROM `{$table}` LIMIT %d OFFSET %d",
				$chunk_size,
				$offset
			);

			$rows = $this->wpdb->get_results( $query, ARRAY_A );

			if ( empty( $rows ) ) {
				break;
			}

			// Add chunk to data.
			$data[] = $rows;
			$total_rows += count( $rows );
			$this->stats['exported_rows'] += count( $rows );

			// Trigger progress callback.
			$this->trigger_progress( 'chunk_complete', array(
				'table' => $table,
				'chunk_rows' => count( $rows ),
				'total_rows' => $total_rows,
				'offset' => $offset,
			) );

			// Move to next chunk.
			$offset += $chunk_size;

			// Break if we've exported all rows.
			if ( $total_rows >= $row_count ) {
				break;
			}
		}

		return $data;
	}

	/**
	 * Get tables to export.
	 *
	 * @param array $include Tables to include.
	 * @param array $exclude Tables to exclude.
	 * @return array Table names.
	 */
	private function get_tables_to_export( $include = array(), $exclude = array() ) {
		$tables = array();

		// Only tables with this site's prefix.
		$all_tables = \Crateship\Services\Migration\SafeDbDump::get_prefixed_tables( $this->wpdb->prefix );

		if ( empty( $all_tables ) ) {
			return $tables;
		}

		// Filter by include list.
		if ( ! empty( $include ) ) {
			$tables = array_intersect( $all_tables, $include );
		} else {
			$tables = $all_tables;
		}

		// Filter by exclude list.
		if ( ! empty( $exclude ) ) {
			$tables = array_diff( $tables, $exclude );
		}

		// Add default exclusions if not specified.
		if ( empty( $exclude ) ) {
			$default_excludes = array(
				$this->wpdb->prefix . 'options',
			);
			$tables = array_diff( $tables, $default_excludes );
		}

		return array_values( $tables );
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
	 * Get export statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Get table row count.
	 *
	 * @param string $table Table name.
	 * @return int Row count.
	 */
	public function get_table_row_count( $table ) {
		return (int) $this->wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	/**
	 * Get table size.
	 *
	 * @param string $table Table name.
	 * @return int Size in bytes.
	 */
	public function get_table_size( $table ) {
		$status = $this->wpdb->get_row( "SHOW TABLE STATUS LIKE '{$table}'", ARRAY_A );
		
		if ( ! $status ) {
			return 0;
		}

		return (int) ( $status['Data_length'] + $status['Index_length'] );
	}

	/**
	 * Get all WordPress tables.
	 *
	 * @return array Table names.
	 */
	public function get_all_tables() {
		return \Crateship\Services\Migration\SafeDbDump::get_prefixed_tables( $this->wpdb->prefix );
	}

	/**
	 * Validate table exists.
	 *
	 * @param string $table Table name.
	 * @return bool True if exists.
	 */
	public function table_exists( $table ) {
		$table = $this->wpdb->esc_like( $table );
		$result = $this->wpdb->get_var( $this->wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
		return ! empty( $result );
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
