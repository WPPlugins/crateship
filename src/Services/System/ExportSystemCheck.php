<?php
/**
 * ExportSystemCheck
 *
 * Validates system compatibility for export operations.
 *
 * @package Crateship\Services\System
 */

namespace Crateship\Services\System;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ExportSystemCheck Class
 */
class ExportSystemCheck {

	/**
	 * Minimum PHP version.
	 *
	 * @var string
	 */
	private $min_php_version = '8.0';

	/**
	 * Required PHP extensions.
	 *
	 * @var array
	 */
	private $required_extensions = array( 'zip', 'json', 'mbstring' );

	/**
	 * Minimum disk space (bytes).
	 *
	 * @var int
	 */
	private $min_disk_space = 524288000; // 500MB

	/**
	 * Run all system checks.
	 *
	 * @return array Check results.
	 */
	public function run_checks() {
		$checks = array(
			'php_version' => $this->check_php_version(),
			'extensions' => $this->check_extensions(),
			'disk_space' => $this->check_disk_space(),
			'temp_dir' => $this->check_temp_dir(),
			'backup_dir' => $this->check_backup_dir(),
			'database' => $this->check_database(),
			'memory_limit' => $this->check_memory_limit(),
			'execution_time' => $this->check_execution_time(),
		);

		$all_passed = true;
		$warnings = array();

		foreach ( $checks as $check_name => $result ) {
			if ( ! $result['passed'] ) {
				if ( isset( $result['severity'] ) && $result['severity'] === 'warning' ) {
					$warnings[] = $result['message'];
				} else {
					$all_passed = false;
				}
			}
		}

		return array(
			'passed' => $all_passed,
			'warnings' => $warnings,
			'checks' => $checks,
		);
	}

	/**
	 * Check PHP version.
	 *
	 * @return array Check result.
	 */
	private function check_php_version() {
		$current_version = PHP_VERSION;
		$passed = version_compare( $current_version, $this->min_php_version, '>=' );

		return array(
			'passed' => $passed,
			'message' => sprintf(
				'PHP %s (required: %s+)',
				$current_version,
				$this->min_php_version
			),
			'severity' => 'error',
		);
	}

	/**
	 * Check required PHP extensions.
	 *
	 * @return array Check result.
	 */
	private function check_extensions() {
		$missing = array();
		foreach ( $this->required_extensions as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$missing[] = $ext;
			}
		}

		$passed = empty( $missing );

		return array(
			'passed' => $passed,
			'message' => $passed ? 'All required extensions loaded' : 'Missing: ' . implode( ', ', $missing ),
			'missing' => $missing,
			'severity' => 'error',
		);
	}

	/**
	 * Check available disk space.
	 *
	 * @return array Check result.
	 */
	private function check_disk_space() {
		$free_space = disk_free_space( CRATESHIP_DATA_DIR );
		$passed = $free_space !== false && $free_space >= $this->min_disk_space;

		$free_mb = $free_space !== false ? round( $free_space / 1048576, 2 ) : 0;
		$required_mb = round( $this->min_disk_space / 1048576, 2 );

		return array(
			'passed' => $passed,
			'message' => sprintf(
				'%s MB free (required: %s MB)',
				$free_mb,
				$required_mb
			),
			'free_space' => $free_space,
			'severity' => 'error',
		);
	}

	/**
	 * Check temp directory is writable.
	 *
	 * @return array Check result.
	 */
	private function check_temp_dir() {
		$temp_dir = CRATESHIP_DATA_DIR . 'temp';

		if ( ! file_exists( $temp_dir ) ) {
			@wp_mkdir_p( $temp_dir );
		}

		$writable = is_writable( $temp_dir );
		$passed = $writable;

		return array(
			'passed' => $passed,
			'message' => $passed ? 'Temp directory writable' : 'Temp directory not writable',
			'path' => $temp_dir,
			'severity' => 'error',
		);
	}

	/**
	 * Check backup directory is writable.
	 *
	 * @return array Check result.
	 */
	private function check_backup_dir() {
		$backup_dir = CRATESHIP_DATA_DIR . 'backups';

		if ( ! file_exists( $backup_dir ) ) {
			@wp_mkdir_p( $backup_dir );
		}

		$writable = is_writable( $backup_dir );
		$passed = $writable;

		return array(
			'passed' => $passed,
			'message' => $passed ? 'Backup directory writable' : 'Backup directory not writable',
			'path' => $backup_dir,
			'severity' => 'error',
		);
	}

	/**
	 * Check database permissions.
	 *
	 * @return array Check result.
	 */
	private function check_database() {
		global $wpdb;

		try {
			// Test SELECT permission.
			$result = $wpdb->get_var( "SELECT 1" );
			$select_ok = $result === '1';

			// Test if we can get table info.
			$tables = $wpdb->get_col( "SHOW TABLES" );
			$tables_ok = is_array( $tables );

			$passed = $select_ok && $tables_ok;

			return array(
				'passed' => $passed,
				'message' => $passed ? 'Database permissions OK' : 'Insufficient database permissions',
				'severity' => 'error',
			);
		} catch ( \Exception $e ) {
			return array(
				'passed' => false,
				'message' => 'Database error: ' . $e->getMessage(),
				'severity' => 'error',
			);
		}
	}

	/**
	 * Check memory limit.
	 *
	 * @return array Check result.
	 */
	private function check_memory_limit() {
		$memory_limit = ini_get( 'memory_limit' );
		$memory_bytes = $this->convert_to_bytes( $memory_limit );
		$recommended = 134217728; // 128MB
		$passed = $memory_bytes >= $recommended;

		$severity = $passed ? 'info' : 'warning';

		return array(
			'passed' => $passed,
			'message' => sprintf(
				'Memory limit: %s (recommended: 128MB)',
				$memory_limit
			),
			'limit' => $memory_limit,
			'severity' => $severity,
		);
	}

	/**
	 * Check max execution time.
	 *
	 * @return array Check result.
	 */
	private function check_execution_time() {
		$max_execution_time = ini_get( 'max_execution_time' );
		$recommended = 30;
		$passed = $max_execution_time >= $recommended || $max_execution_time == 0;

		$severity = $passed ? 'info' : 'warning';

		return array(
			'passed' => $passed,
			'message' => sprintf(
				'Max execution time: %s seconds (recommended: 30s)',
				$max_execution_time == 0 ? 'unlimited' : $max_execution_time
			),
			'limit' => $max_execution_time,
			'severity' => $severity,
		);
	}

	/**
	 * Convert shorthand memory notation to bytes.
	 *
	 * @param string $value Memory value.
	 * @return int Bytes.
	 */
	private function convert_to_bytes( $value ) {
		$value = trim( $value );
		$last = strtolower( $value[ strlen( $value ) - 1 ] );
		$value = (int) $value;

		switch ( $last ) {
			case 'g':
				$value *= 1024;
			case 'm':
				$value *= 1024;
			case 'k':
				$value *= 1024;
		}

		return $value;
	}
}
