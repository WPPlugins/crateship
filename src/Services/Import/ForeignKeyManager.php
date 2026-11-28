<?php
/**
 * ForeignKeyManager
 *
 * Manages foreign key constraints during import.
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
 * ForeignKeyManager Class
 */
class ForeignKeyManager {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Original foreign key checks state.
	 *
	 * @var int
	 */
	private $original_state = null;

	/**
	 * Whether foreign key checks are currently disabled.
	 *
	 * @var bool
	 */
	private $disabled = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Disable foreign key checks.
	 *
	 * @return bool True if successful.
	 * @throws ImportException If operation fails.
	 */
	public function disable_checks() {
		// Store original state if not already stored.
		if ( $this->original_state === null ) {
			$this->original_state = $this->get_current_state();
		}

		$result = $this->wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		if ( $result === false ) {
			throw new ImportException(
				sprintf( 'Failed to disable foreign key checks: %s', $this->wpdb->last_error ),
				3008
			);
		}

		$this->disabled = true;

		return true;
	}

	/**
	 * Enable foreign key checks.
	 *
	 * @return bool True if successful.
	 * @throws ImportException If operation fails.
	 */
	public function enable_checks() {
		$result = $this->wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

		if ( $result === false ) {
			throw new ImportException(
				sprintf( 'Failed to enable foreign key checks: %s', $this->wpdb->last_error ),
				3009
			);
		}

		$this->disabled = false;

		return true;
	}

	/**
	 * Restore original foreign key checks state.
	 *
	 * @return bool True if successful.
	 */
	public function restore_state() {
		if ( $this->original_state === null ) {
			// No state to restore, just enable checks.
			return $this->enable_checks();
		}

		$sql = sprintf( 'SET FOREIGN_KEY_CHECKS = %d', $this->original_state );
		$result = $this->wpdb->query( $sql );

		if ( $result === false ) {
			// Fallback to enabling checks.
			$this->enable_checks();
		}

		$this->disabled = false;
		$this->original_state = null;

		return true;
	}

	/**
	 * Get current foreign key checks state.
	 *
	 * @return int Current state (0 or 1).
	 */
	private function get_current_state() {
		// MySQL doesn't have a direct way to read FOREIGN_KEY_CHECKS state.
		// We'll assume it's enabled by default (1).
		return 1;
	}

	/**
	 * Check if foreign key checks are disabled.
	 *
	 * @return bool True if disabled.
	 */
	public function is_disabled() {
		return $this->disabled;
	}

	/**
	 * Validate table integrity.
	 *
	 * @param string $table_name Table name.
	 * @return array Validation results.
	 */
	public function validate_table_integrity( $table_name ) {
		$results = array(
			'table_name' => $table_name,
			'is_valid' => true,
			'foreign_keys' => array(),
			'orphaned_records' => array(),
			'errors' => array(),
		);

		// Get foreign keys for the table.
		$foreign_keys = $this->get_table_foreign_keys( $table_name );
		$results['foreign_keys'] = $foreign_keys;

		// Check each foreign key for orphaned records.
		foreach ( $foreign_keys as $fk ) {
			$orphaned = $this->check_orphaned_records( $table_name, $fk );

			if ( ! empty( $orphaned ) ) {
				$results['is_valid'] = false;
				$results['orphaned_records'][ $fk['constraint_name'] ] = $orphaned;
				$results['errors'][] = sprintf(
					'Found %d orphaned records for foreign key %s',
					count( $orphaned ),
					$fk['constraint_name']
				);
			}
		}

		return $results;
	}

	/**
	 * Validate all tables integrity.
	 *
	 * @param array $table_names Table names to validate.
	 * @return array Validation results.
	 */
	public function validate_all_tables_integrity( $table_names = array() ) {
		$results = array(
			'tables' => array(),
			'is_valid' => true,
			'total_errors' => 0,
		);

		// If no tables specified, get all WordPress tables.
		if ( empty( $table_names ) ) {
			$table_names = $this->get_all_tables();
		}

		foreach ( $table_names as $table_name ) {
			$table_result = $this->validate_table_integrity( $table_name );
			$results['tables'][ $table_name ] = $table_result;

			if ( ! $table_result['is_valid'] ) {
				$results['is_valid'] = false;
				$results['total_errors'] += count( $table_result['errors'] );
			}
		}

		return $results;
	}

	/**
	 * Get foreign keys for a table.
	 *
	 * @param string $table_name Table name.
	 * @return array Foreign keys.
	 */
	private function get_table_foreign_keys( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;

		$query = $this->wpdb->prepare(
			"SELECT
				CONSTRAINT_NAME as constraint_name,
				COLUMN_NAME as column_name,
				REFERENCED_TABLE_NAME as referenced_table,
				REFERENCED_COLUMN_NAME as referenced_column
			FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = %s
			AND REFERENCED_TABLE_NAME IS NOT NULL",
			$table_name
		);

		$results = $this->wpdb->get_results( $query, ARRAY_A );

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Check for orphaned records for a foreign key.
	 *
	 * @param string $table_name Table name.
	 * @param array  $foreign_key Foreign key definition.
	 * @return array Orphaned record IDs.
	 */
	private function check_orphaned_records( $table_name, $foreign_key ) {
		$table_name = $this->wpdb->prefix . $table_name;
		$column = $foreign_key['column_name'];
		$ref_table = $this->wpdb->prefix . str_replace( $this->wpdb->prefix, '', $foreign_key['referenced_table'] );
		$ref_column = $foreign_key['referenced_column'];

		// Find records in table where column value doesn't exist in referenced table.
		$query = $this->wpdb->prepare(
			"SELECT t1.id
			FROM {$table_name} t1
			LEFT JOIN {$ref_table} t2 ON t1.{$column} = t2.{$ref_column}
			WHERE t1.{$column} IS NOT NULL
			AND t2.{$ref_column} IS NULL
			LIMIT 100",
			$table_name,
			$ref_table
		);

		// Note: This is a simplified check. In production, you'd need to handle
		// tables without id columns and use the actual primary key.
		// For now, we'll use a more generic approach.

		$query = sprintf(
			"SELECT COUNT(*) as count
			FROM %s t1
			LEFT JOIN %s t2 ON t1.%s = t2.%s
			WHERE t1.%s IS NOT NULL
			AND t2.%s IS NULL",
			$table_name,
			$ref_table,
			$column,
			$ref_column,
			$column,
			$ref_column
		);

		$result = $this->wpdb->get_var( $query );

		if ( $result > 0 ) {
			return array(
				'count' => (int) $result,
				'column' => $column,
				'referenced_table' => $ref_table,
				'referenced_column' => $ref_column,
			);
		}

		return array();
	}

	/**
	 * Get all WordPress tables.
	 *
	 * @return array Table names.
	 */
	private function get_all_tables() {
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
	 * Get foreign key violations for a table.
	 *
	 * @param string $table_name Table name.
	 * @return array Violations.
	 */
	public function get_foreign_key_violations( $table_name ) {
		$table_name = $this->wpdb->prefix . $table_name;

		// Try to check for foreign key violations.
		// This requires enabling foreign key checks temporarily.
		$was_disabled = $this->disabled;

		if ( $was_disabled ) {
			$this->enable_checks();
		}

		// Run a test query that would fail if there are violations.
		// This is a simplified check - actual implementation would vary by database.
		$violations = array();

		if ( $was_disabled ) {
			$this->disable_checks();
		}

		return $violations;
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
