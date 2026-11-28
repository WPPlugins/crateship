<?php
/**
 * RollbackManager
 *
 * Manages rollback operations for failed imports.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

use Crateship\Exceptions\RecoveryException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RollbackManager Class
 */
class RollbackManager {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Backup directory.
	 *
	 * @var string
	 */
	private $backup_dir;

	/**
	 * Temporary directory.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * Rollback log.
	 *
	 * @var array
	 */
	private $rollback_log = array();

	/**
	 * Tables created during import.
	 *
	 * @var array
	 */
	private $created_tables = array();

	/**
	 * Tables modified during import.
	 *
	 * @var array
	 */
	private $modified_tables = array();

	/**
	 * Backup files created.
	 *
	 * @var array
	 */
	private $backup_files = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->backup_dir = CRATESHIP_DATA_DIR . 'temp/backups';
		$this->temp_dir = CRATESHIP_DATA_DIR . 'temp';
	}

	/**
	 * Set backup directory.
	 *
	 * @param string $dir Backup directory path.
	 * @return void
	 */
	public function set_backup_dir( $dir ) {
		$this->backup_dir = $dir;
	}

	/**
	 * Set temporary directory.
	 *
	 * @param string $dir Temporary directory path.
	 * @return void
	 */
	public function set_temp_dir( $dir ) {
		$this->temp_dir = $dir;
	}

	/**
	 * Register table as created during import.
	 *
	 * @param string $table_name Table name.
	 * @return void
	 */
	public function register_created_table( $table_name ) {
		$this->created_tables[] = $table_name;
	}

	/**
	 * Register table as modified during import.
	 *
	 * @param string $table_name Table name.
	 * @return void
	 */
	public function register_modified_table( $table_name ) {
		$this->modified_tables[] = $table_name;
	}

	/**
	 * Register backup file.
	 *
	 * @param string $file_path Backup file path.
	 * @return void
	 */
	public function register_backup_file( $file_path ) {
		$this->backup_files[] = $file_path;
	}

	/**
	 * Rollback failed database import.
	 *
	 * @param array $options Rollback options.
	 * @return array Recovery report.
	 * @throws RecoveryException If rollback fails critically.
	 */
	public function rollback( $options = array() ) {
		$defaults = array(
			'drop_created_tables' => true,
			'restore_modified_tables' => true,
			'remove_temp_data' => true,
			'keep_backups' => false,
		);

		$options = wp_parse_args( $options, $defaults );

		// Initialize rollback log.
		$this->rollback_log = array(
			'start_time' => microtime( true ),
			'actions' => array(),
			'success' => true,
			'errors' => array(),
		);

		try {
			// Drop tables created during import.
			if ( $options['drop_created_tables'] ) {
				$this->drop_created_tables();
			}

			// Restore modified tables from backup.
			if ( $options['restore_modified_tables'] ) {
				$this->restore_modified_tables();
			}

			// Remove temporary data.
			if ( $options['remove_temp_data'] ) {
				$this->remove_temp_data();
			}

			// Remove backup files if not keeping them.
			if ( ! $options['keep_backups'] ) {
				$this->remove_backup_files();
			}

			// Finalize rollback log.
			$this->rollback_log['end_time'] = microtime( true );
			$this->rollback_log['duration'] = round( $this->rollback_log['end_time'] - $this->rollback_log['start_time'], 3 );

			return $this->generate_recovery_report();

		} catch ( \Exception $e ) {
			$this->rollback_log['success'] = false;
			$this->rollback_log['errors'][] = array(
				'message' => $e->getMessage(),
				'time' => microtime( true ),
			);

			throw new RecoveryException(
				sprintf( 'Rollback failed: %s', $e->getMessage() ),
				4001,
				$e
			);
		}
	}

	/**
	 * Drop tables created during import.
	 *
	 * @return void
	 */
	private function drop_created_tables() {
		foreach ( $this->created_tables as $table_name ) {
			$table_name = $this->wpdb->prefix . $table_name;

			// Check if table exists.
			if ( ! $this->table_exists( $table_name ) ) {
				$this->log_action( 'drop_table', array(
					'table_name' => $table_name,
					'status' => 'skipped',
					'reason' => 'table does not exist',
				) );
				continue;
			}

			// Drop table.
			$result = $this->wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->log_action( 'drop_table', array(
					'table_name' => $table_name,
					'status' => 'failed',
					'error' => $error,
				) );
				$this->rollback_log['errors'][] = array(
					'action' => 'drop_table',
					'table_name' => $table_name,
					'error' => $error,
				);
			} else {
				$this->log_action( 'drop_table', array(
					'table_name' => $table_name,
					'status' => 'success',
				) );
			}
		}
	}

	/**
	 * Restore modified tables from backup.
	 *
	 * @return void
	 */
	private function restore_modified_tables() {
		foreach ( $this->modified_tables as $table_name ) {
			$backup_file = $this->backup_dir . '/' . $table_name . '.sql';

			// Check if backup file exists.
			if ( ! file_exists( $backup_file ) ) {
				$this->log_action( 'restore_table', array(
					'table_name' => $table_name,
					'status' => 'skipped',
					'reason' => 'backup file not found',
				) );
				continue;
			}

			// Read backup SQL.
			$sql = file_get_contents( $backup_file );
			if ( $sql === false ) {
				$this->log_action( 'restore_table', array(
					'table_name' => $table_name,
					'status' => 'failed',
					'error' => 'failed to read backup file',
				) );
				continue;
			}

			// Drop existing table.
			$table_name_full = $this->wpdb->prefix . $table_name;
			$this->wpdb->query( "DROP TABLE IF EXISTS {$table_name_full}" );

			// Execute backup SQL.
			$result = $this->wpdb->query( $sql );

			if ( $result === false ) {
				$error = $this->wpdb->last_error;
				$this->log_action( 'restore_table', array(
					'table_name' => $table_name,
					'status' => 'failed',
					'error' => $error,
				) );
				$this->rollback_log['errors'][] = array(
					'action' => 'restore_table',
					'table_name' => $table_name,
					'error' => $error,
				);
			} else {
				$this->log_action( 'restore_table', array(
					'table_name' => $table_name,
					'status' => 'success',
				) );
			}
		}
	}

	/**
	 * Remove temporary data.
	 *
	 * @return void
	 */
	private function remove_temp_data() {
		// Remove extraction directories.
		$extraction_dirs = glob( $this->temp_dir . '/extracted/*', GLOB_ONLYDIR );

		if ( is_array( $extraction_dirs ) ) {
			foreach ( $extraction_dirs as $dir ) {
				$this->remove_directory( $dir );
				$this->log_action( 'remove_temp_dir', array(
					'directory' => $dir,
					'status' => 'success',
				) );
			}
		}

		// Remove upload chunks.
		$chunk_dirs = glob( $this->temp_dir . '/chunks/*', GLOB_ONLYDIR );

		if ( is_array( $chunk_dirs ) ) {
			foreach ( $chunk_dirs as $dir ) {
				$this->remove_directory( $dir );
				$this->log_action( 'remove_chunk_dir', array(
					'directory' => $dir,
					'status' => 'success',
				) );
			}
		}

		// Remove uploaded files.
		$upload_files = glob( $this->temp_dir . '/uploads/*' );

		if ( is_array( $upload_files ) ) {
			foreach ( $upload_files as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
					$this->log_action( 'remove_upload_file', array(
						'file' => $file,
						'status' => 'success',
					) );
				}
			}
		}
	}

	/**
	 * Remove backup files.
	 *
	 * @return void
	 */
	private function remove_backup_files() {
		foreach ( $this->backup_files as $file_path ) {
			if ( file_exists( $file_path ) ) {
				unlink( $file_path );
				$this->log_action( 'remove_backup_file', array(
					'file' => $file_path,
					'status' => 'success',
				) );
			}
		}

		// Remove backup directory if empty.
		if ( is_dir( $this->backup_dir ) ) {
			$this->remove_directory( $this->backup_dir );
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
			crateship_log_error( sprintf( 'Error removing directory: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Check if table exists.
	 *
	 * @param string $table_name Table name.
	 * @return bool True if exists.
	 */
	private function table_exists( $table_name ) {
		$query = $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name );
		return $this->wpdb->get_var( $query ) === $table_name;
	}

	/**
	 * Log rollback action.
	 *
	 * @param string $action Action name.
	 * @param array  $data Action data.
	 * @return void
	 */
	private function log_action( $action, $data = array() ) {
		$this->rollback_log['actions'][] = array(
			'action' => $action,
			'time' => microtime( true ),
			'data' => $data,
		);
	}

	/**
	 * Generate recovery report.
	 *
	 * @return array Recovery report.
	 */
	private function generate_recovery_report() {
		$actions_summary = array(
			'total' => count( $this->rollback_log['actions'] ),
			'success' => 0,
			'failed' => 0,
			'skipped' => 0,
		);

		foreach ( $this->rollback_log['actions'] as $action ) {
			$status = isset( $action['data']['status'] ) ? $action['data']['status'] : 'unknown';
			if ( $status === 'success' ) {
				$actions_summary['success']++;
			} elseif ( $status === 'failed' ) {
				$actions_summary['failed']++;
			} elseif ( $status === 'skipped' ) {
				$actions_summary['skipped']++;
			}
		}

		return array(
			'success' => $this->rollback_log['success'],
			'summary' => array(
				'tables_dropped' => count( $this->created_tables ),
				'tables_restored' => count( $this->modified_tables ),
				'temp_files_removed' => $actions_summary['success'],
				'errors' => count( $this->rollback_log['errors'] ),
				'duration' => $this->rollback_log['duration'],
			),
			'actions' => $this->rollback_log['actions'],
			'actions_summary' => $actions_summary,
			'errors' => $this->rollback_log['errors'],
		);
	}

	/**
	 * Create backup of table before modification.
	 *
	 * @param string $table_name Table name.
	 * @return bool True if successful.
	 */
	public function create_table_backup( $table_name ) {
		$table_name_full = $this->wpdb->prefix . $table_name;

		if ( ! $this->table_exists( $table_name_full ) ) {
			return false;
		}

		// Create backup directory if not exists.
		if ( ! wp_mkdir_p( $this->backup_dir ) ) {
			return false;
		}

		// Export table structure and data.
		$backup_file = $this->backup_dir . '/' . $table_name . '.sql';

		// Use mysqldump if available, otherwise use PHP export.
		$sql = $this->export_table_sql( $table_name_full );

		if ( $sql === false ) {
			return false;
		}

		// Write to file.
		$result = file_put_contents( $backup_file, $sql );

		if ( $result === false ) {
			return false;
		}

		$this->register_backup_file( $backup_file );

		return true;
	}

	/**
	 * Export table SQL.
	 *
	 * @param string $table_name Full table name.
	 * @return string|false SQL or false on failure.
	 */
	private function export_table_sql( $table_name ) {
		// Get table structure.
		$create_table = $this->wpdb->get_var( "SHOW CREATE TABLE {$table_name}", 1 );

		if ( $create_table === null ) {
			return false;
		}

		$sql = "DROP TABLE IF EXISTS {$table_name};\n";
		$sql .= $create_table . ";\n";

		// Get table data.
		$rows = $this->wpdb->get_results( "SELECT * FROM {$table_name}", ARRAY_A );

		if ( is_array( $rows ) && ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				$columns = array_keys( $row );
				$values = array_values( $row );

				$escaped_columns = array_map( function( $col ) {
					return "`{$col}`";
				}, $columns );

				$escaped_values = array_map( function( $val ) {
					if ( $val === null ) {
						return 'NULL';
					}
					return $this->wpdb->prepare( '%s', $val );
				}, $values );

				$sql .= "INSERT INTO {$table_name} (" . implode( ', ', $escaped_columns ) . ") VALUES (" . implode( ', ', $escaped_values ) . ");\n";
			}
		}

		return $sql;
	}

	/**
	 * Get rollback log.
	 *
	 * @return array Rollback log.
	 */
	public function get_rollback_log() {
		return $this->rollback_log;
	}

	/**
	 * Get created tables.
	 *
	 * @return array Created tables.
	 */
	public function get_created_tables() {
		return $this->created_tables;
	}

	/**
	 * Get modified tables.
	 *
	 * @return array Modified tables.
	 */
	public function get_modified_tables() {
		return $this->modified_tables;
	}

	/**
	 * Get backup files.
	 *
	 * @return array Backup files.
	 */
	public function get_backup_files() {
		return $this->backup_files;
	}

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	public function reset() {
		$this->created_tables = array();
		$this->modified_tables = array();
		$this->backup_files = array();
		$this->rollback_log = array();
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
