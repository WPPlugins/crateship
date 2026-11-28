<?php
/**
 * DatabaseValidator
 *
 * Validates imported database structure and data.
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
 * DatabaseValidator Class
 */
class DatabaseValidator {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Expected table structure from manifest.
	 *
	 * @var array
	 */
	private $expected_tables = array();

	/**
	 * Expected row counts.
	 *
	 * @var array
	 */
	private $expected_row_counts = array();

	/**
	 * Validation results.
	 *
	 * @var array
	 */
	private $validation_results = array();

	/**
	 * SQL errors detected.
	 *
	 * @var array
	 */
	private $sql_errors = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Set expected tables from manifest.
	 *
	 * @param array $tables Expected table structure.
	 * @return void
	 */
	public function set_expected_tables( $tables ) {
		$this->expected_tables = is_array( $tables ) ? $tables : array();
	}

	/**
	 * Set expected row counts.
	 *
	 * @param array $row_counts Expected row counts per table.
	 * @return void
	 */
	public function set_expected_row_counts( $row_counts ) {
		$this->expected_row_counts = is_array( $row_counts ) ? $row_counts : array();
	}

	/**
	 * Validate imported database.
	 *
	 * @param array $options Validation options.
	 * @return array Validation report.
	 */
	public function validate( $options = array() ) {
		$defaults = array(
			'check_row_counts' => true,
			'check_table_structure' => true,
			'check_missing_tables' => true,
			'check_sql_errors' => true,
		);

		$options = wp_parse_args( $options, $defaults );

		// Initialize validation results.
		$this->validation_results = array(
			'is_valid' => true,
			'tables_validated' => 0,
			'tables_with_errors' => 0,
			'missing_tables' => array(),
			'row_count_mismatches' => array(),
			'structure_issues' => array(),
			'sql_errors' => array(),
			'warnings' => array(),
			'validation_time' => microtime( true ),
		);

		$this->sql_errors = array();

		// Check for missing tables.
		if ( $options['check_missing_tables'] ) {
			$this->check_missing_tables();
		}

		// Validate table structure.
		if ( $options['check_table_structure'] ) {
			$this->validate_table_structure();
		}

		// Check row counts.
		if ( $options['check_row_counts'] ) {
			$this->check_row_counts();
		}

		// Check for SQL errors.
		if ( $options['check_sql_errors'] ) {
			$this->check_sql_errors();
		}

		// Finalize validation.
		$this->validation_results['is_valid'] = empty( $this->validation_results['missing_tables'] ) &&
			empty( $this->validation_results['row_count_mismatches'] ) &&
			empty( $this->validation_results['structure_issues'] ) &&
			empty( $this->validation_results['sql_errors'] );

		$this->validation_results['validation_time'] = round( microtime( true ) - $this->validation_results['validation_time'], 3 );

		return $this->generate_report();
	}

	/**
	 * Check for missing tables.
	 *
	 * @return void
	 */
	private function check_missing_tables() {
		$actual_tables = $this->get_actual_tables();

		foreach ( $this->expected_tables as $table_name => $expected ) {
			if ( ! in_array( $table_name, $actual_tables, true ) ) {
				$this->validation_results['missing_tables'][] = array(
					'table_name' => $table_name,
					'expected' => $expected,
				);
				$this->validation_results['is_valid'] = false;
			}
		}
	}

	/**
	 * Validate table structure.
	 *
	 * @return void
	 */
	private function validate_table_structure() {
		$actual_tables = $this->get_actual_tables();

		foreach ( $actual_tables as $table_name ) {
			// Skip if not in expected tables (already reported as missing).
			if ( ! isset( $this->expected_tables[ $table_name ] ) ) {
				continue;
			}

			$this->validation_results['tables_validated']++;

			$expected_structure = $this->expected_tables[ $table_name ];
			$actual_structure = $this->get_table_structure( $table_name );

			// Compare columns.
			$issues = $this->compare_table_structure( $expected_structure, $actual_structure );

			if ( ! empty( $issues ) ) {
				$this->validation_results['structure_issues'][ $table_name ] = $issues;
				$this->validation_results['tables_with_errors']++;
			}
		}
	}

	/**
	 * Check row counts.
	 *
	 * @return void
	 */
	private function check_row_counts() {
		$actual_tables = $this->get_actual_tables();

		foreach ( $this->expected_row_counts as $table_name => $expected_count ) {
			if ( ! in_array( $table_name, $actual_tables, true ) ) {
				// Table missing, already reported.
				continue;
			}

			$actual_count = $this->get_table_row_count( $table_name );

			if ( $actual_count !== $expected_count ) {
				$this->validation_results['row_count_mismatches'][] = array(
					'table_name' => $table_name,
					'expected' => $expected_count,
					'actual' => $actual_count,
					'difference' => $actual_count - $expected_count,
				);
				$this->validation_results['tables_with_errors']++;
			}
		}
	}

	/**
	 * Check for SQL errors.
	 *
	 * @return void
	 */
	private function check_sql_errors() {
		// Check for common SQL error indicators.
		$error_patterns = array(
			'ERROR',
			'WARNING',
			'failed',
			'corrupt',
			'crashed',
		);

		foreach ( $this->get_actual_tables() as $table_name ) {
			// Check table status.
			$status = $this->get_table_status( $table_name );

			if ( ! empty( $status ) ) {
				foreach ( $error_patterns as $pattern ) {
					if ( stripos( $status, $pattern ) !== false ) {
						$this->validation_results['sql_errors'][] = array(
							'table_name' => $table_name,
							'error' => $status,
							'pattern' => $pattern,
						);
						$this->validation_results['tables_with_errors']++;
						break;
					}
				}
			}
		}

		// Check for any recent WordPress database errors.
		$wp_db_errors = $this->wpdb->last_error;
		if ( ! empty( $wp_db_errors ) ) {
			$this->validation_results['sql_errors'][] = array(
				'table_name' => 'global',
				'error' => $wp_db_errors,
				'pattern' => 'wpdb_last_error',
			);
		}
	}

	/**
	 * Get actual tables in database.
	 *
	 * @return array Table names.
	 */
	private function get_actual_tables() {
		$prefix = $this->wpdb->prefix;
		$query = $this->wpdb->prepare(
			"SHOW TABLES LIKE %s",
			$prefix . '%'
		);

		$tables = $this->wpdb->get_col( $query );

		// Remove prefix from table names.
		$tables = array_map( function( $table ) use ( $prefix ) {
			return str_replace( $prefix, '', $table );
		}, $tables );

		return is_array( $tables ) ? $tables : array();
	}

	/**
	 * Get table structure.
	 *
	 * @param string $table_name Table name.
	 * @return array Table structure.
	 */
	private function get_table_structure( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;

		$query = $this->wpdb->prepare(
			"DESCRIBE %s",
			$table_name
		);

		$columns = $this->wpdb->get_results( $query, ARRAY_A );

		$structure = array(
			'columns' => array(),
			'indexes' => array(),
		);

		if ( is_array( $columns ) ) {
			foreach ( $columns as $column ) {
				$structure['columns'][ $column['Field'] ] = array(
					'type' => $column['Type'],
					'null' => $column['Null'] === 'YES',
					'key' => $column['Key'],
					'default' => $column['Default'],
					'extra' => $column['Extra'],
				);
			}
		}

		// Get indexes.
		$index_query = $this->wpdb->prepare(
			"SHOW INDEX FROM %s",
			$table_name
		);

		$indexes = $this->wpdb->get_results( $index_query, ARRAY_A );

		if ( is_array( $indexes ) ) {
			foreach ( $indexes as $index ) {
				$index_name = $index['Key_name'];
				if ( ! isset( $structure['indexes'][ $index_name ] ) ) {
					$structure['indexes'][ $index_name ] = array(
						'columns' => array(),
						'unique' => $index['Non_unique'] == 0,
						'type' => $index['Index_type'],
					);
				}
				$structure['indexes'][ $index_name ]['columns'][] = $index['Column_name'];
			}
		}

		return $structure;
	}

	/**
	 * Compare table structures.
	 *
	 * @param array $expected Expected structure.
	 * @param array $actual Actual structure.
	 * @return array Issues found.
	 */
	private function compare_table_structure( $expected, $actual ) {
		$issues = array();

		// Compare columns.
		$expected_columns = isset( $expected['columns'] ) ? $expected['columns'] : array();
		$actual_columns = isset( $actual['columns'] ) ? $actual['columns'] : array();

		// Check for missing columns.
		foreach ( array_keys( $expected_columns ) as $column_name ) {
			if ( ! isset( $actual_columns[ $column_name ] ) ) {
				$issues[] = array(
					'type' => 'missing_column',
					'column' => $column_name,
					'severity' => 'error',
				);
			}
		}

		// Check for extra columns.
		foreach ( array_keys( $actual_columns ) as $column_name ) {
			if ( ! isset( $expected_columns[ $column_name ] ) ) {
				$issues[] = array(
					'type' => 'extra_column',
					'column' => $column_name,
					'severity' => 'warning',
				);
			}
		}

		// Compare column types.
		foreach ( $expected_columns as $column_name => $column_def ) {
			if ( isset( $actual_columns[ $column_name ] ) ) {
				$actual_def = $actual_columns[ $column_name ];
				if ( $column_def['type'] !== $actual_def['type'] ) {
					$issues[] = array(
						'type' => 'column_type_mismatch',
						'column' => $column_name,
						'expected' => $column_def['type'],
						'actual' => $actual_def['type'],
						'severity' => 'warning',
					);
				}
			}
		}

		// Compare indexes.
		$expected_indexes = isset( $expected['indexes'] ) ? $expected['indexes'] : array();
		$actual_indexes = isset( $actual['indexes'] ) ? $actual['indexes'] : array();

		foreach ( $expected_indexes as $index_name => $index_def ) {
			if ( ! isset( $actual_indexes[ $index_name ] ) ) {
				$issues[] = array(
					'type' => 'missing_index',
					'index' => $index_name,
					'severity' => 'warning',
				);
			}
		}

		return $issues;
	}

	/**
	 * Get table row count.
	 *
	 * @param string $table_name Table name.
	 * @return int Row count.
	 */
	private function get_table_row_count( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;

		$query = $this->wpdb->prepare(
			"SELECT COUNT(*) FROM %s",
			$table_name
		);

		return (int) $this->wpdb->get_var( $query );
	}

	/**
	 * Get table status.
	 *
	 * @param string $table_name Table name.
	 * @return string Table status.
	 */
	private function get_table_status( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;

		$query = $this->wpdb->prepare(
			"SHOW TABLE STATUS LIKE %s",
			$table_name
		);

		$status = $this->wpdb->get_row( $query, ARRAY_A );

		if ( $status && isset( $status['Comment'] ) ) {
			return $status['Comment'];
		}

		return '';
	}

	/**
	 * Generate validation report.
	 *
	 * @return array Validation report.
	 */
	private function generate_report() {
		return array(
			'is_valid' => $this->validation_results['is_valid'],
			'summary' => array(
				'tables_validated' => $this->validation_results['tables_validated'],
				'tables_with_errors' => $this->validation_results['tables_with_errors'],
				'missing_tables_count' => count( $this->validation_results['missing_tables'] ),
				'row_count_mismatches_count' => count( $this->validation_results['row_count_mismatches'] ),
				'structure_issues_count' => count( $this->validation_results['structure_issues'] ),
				'sql_errors_count' => count( $this->validation_results['sql_errors'] ),
				'validation_time' => $this->validation_results['validation_time'],
			),
			'details' => array(
				'missing_tables' => $this->validation_results['missing_tables'],
				'row_count_mismatches' => $this->validation_results['row_count_mismatches'],
				'structure_issues' => $this->validation_results['structure_issues'],
				'sql_errors' => $this->validation_results['sql_errors'],
				'warnings' => $this->validation_results['warnings'],
			),
		);
	}

	/**
	 * Add SQL error.
	 *
	 * @param string $table_name Table name.
	 * @param string $error Error message.
	 * @return void
	 */
	public function add_sql_error( $table_name, $error ) {
		$this->sql_errors[] = array(
			'table_name' => $table_name,
			'error' => $error,
			'time' => microtime( true ),
		);
	}

	/**
	 * Get SQL errors.
	 *
	 * @return array SQL errors.
	 */
	public function get_sql_errors() {
		return $this->sql_errors;
	}

	/**
	 * Get validation results.
	 *
	 * @return array Validation results.
	 */
	public function get_validation_results() {
		return $this->validation_results;
	}

	/**
	 * Reset validation state.
	 *
	 * @return void
	 */
	public function reset() {
		$this->validation_results = array();
		$this->sql_errors = array();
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
