<?php
/**
 * RestoreLogger
 *
 * Logs restore operations with timestamps.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RestoreLogger Class
 */
class RestoreLogger {

	/**
	 * Log entries.
	 *
	 * @var array
	 */
	private $entries = array();

	/**
	 * Log file path.
	 *
	 * @var string
	 */
	private $log_file;

	/**
	 * Session ID.
	 *
	 * @var string
	 */
	private $session_id;

	/**
	 * Start timestamp.
	 *
	 * @var float
	 */
	private $start_time;

	/**
	 * Constructor.
	 *
	 * @param string $session_id Session ID.
	 */
	public function __construct( $session_id = '' ) {
		$this->session_id = $session_id ?: uniqid( 'restore_', true );
		$this->start_time = microtime( true );
		$this->log_file = CRATESHIP_DATA_DIR . 'logs/restore_' . $this->session_id . '.log';
	}

	/**
	 * Set session ID.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	public function set_session_id( $session_id ) {
		$this->session_id = $session_id;
		$this->log_file = CRATESHIP_DATA_DIR . 'logs/restore_' . $this->session_id . '.log';
	}

	/**
	 * Set log file path.
	 *
	 * @param string $log_file Log file path.
	 * @return void
	 */
	public function set_log_file( $log_file ) {
		$this->log_file = $this->restrict_to_data_dir( $log_file, $this->log_file );
	}

	/**
	 * Log restore step.
	 *
	 * @param string $step Step name.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function log_step( $step, $context = array() ) {
		$this->add_entry( 'step', $step, $context );
	}

	/**
	 * Log warning.
	 *
	 * @param string $message Warning message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function log_warning( $message, $context = array() ) {
		$this->add_entry( 'warning', $message, $context );
	}

	/**
	 * Log error.
	 *
	 * @param string $message Error message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function log_error( $message, $context = array() ) {
		$this->add_entry( 'error', $message, $context );
	}

	/**
	 * Log info.
	 *
	 * @param string $message Info message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function log_info( $message, $context = array() ) {
		$this->add_entry( 'info', $message, $context );
	}

	/**
	 * Log success.
	 *
	 * @param string $message Success message.
	 * @param array  $context Context data.
	 * @return void
	 */
	public function log_success( $message, $context = array() ) {
		$this->add_entry( 'success', $message, $context );
	}

	/**
	 * Add log entry.
	 *
	 * @param string $level Log level.
	 * @param string $message Message.
	 * @param array  $context Context data.
	 * @return void
	 */
	private function add_entry( $level, $message, $context = array() ) {
		$entry = array(
			'timestamp' => microtime( true ),
			'datetime' => current_time( 'mysql' ),
			'level' => $level,
			'message' => $message,
			'context' => $context,
			'session_id' => $this->session_id,
			'elapsed_time' => round( microtime( true ) - $this->start_time, 3 ),
		);

		$this->entries[] = $entry;

		// Write to file immediately.
		$this->write_to_file( $entry );
	}

	/**
	 * Write entry to file.
	 *
	 * @param array $entry Log entry.
	 * @return void
	 */
	private function write_to_file( $entry ) {
		$log_dir = dirname( $this->log_file );

		if ( ! is_dir( $log_dir ) ) {
			wp_mkdir_p( $log_dir );
		}

		$log_line = $this->format_entry( $entry );

		file_put_contents( $this->log_file, $log_line . PHP_EOL, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Format log entry.
	 *
	 * @param array $entry Log entry.
	 * @return string Formatted entry.
	 */
	private function format_entry( $entry ) {
		$timestamp = $entry['datetime'];
		$level = strtoupper( $entry['level'] );
		$message = $entry['message'];

		$formatted = sprintf( '[%s] [%s] %s', $timestamp, $level, $message );

		if ( ! empty( $entry['context'] ) ) {
			$formatted .= ' | Context: ' . json_encode( $entry['context'] );
		}

		return $formatted;
	}

	/**
	 * Export logs to file.
	 *
	 * @param string $format Export format (json, csv, txt).
	 * @param string $output_file Output file path.
	 * @return bool True if successful.
	 */
	public function export( $format = 'json', $output_file = '' ) {
		$default_file = CRATESHIP_DATA_DIR . 'logs/restore_export_' . sanitize_file_name( $this->session_id ) . '.' . sanitize_key( $format );
		$output_file  = empty( $output_file ) ? $default_file : $this->restrict_to_data_dir( $output_file, $default_file );

		switch ( $format ) {
			case 'json':
				return $this->export_json( $output_file );
			case 'csv':
				return $this->export_csv( $output_file );
			case 'txt':
				return $this->export_txt( $output_file );
			default:
				return false;
		}
	}

	/**
	 * Export logs as JSON.
	 *
	 * @param string $output_file Output file path.
	 * @return bool True if successful.
	 */
	private function export_json( $output_file ) {
		$data = array(
			'session_id' => $this->session_id,
			'start_time' => $this->start_time,
			'end_time' => microtime( true ),
			'duration' => round( microtime( true ) - $this->start_time, 3 ),
			'entries' => $this->entries,
		);

		$json = json_encode( $data, JSON_PRETTY_PRINT );

		return file_put_contents( $output_file, $json ) !== false;
	}

	/**
	 * Export logs as CSV.
	 *
	 * @param string $output_file Output file path.
	 * @return bool True if successful.
	 */
	private function export_csv( $output_file ) {
		$handle = fopen( $output_file, 'w' );

		if ( $handle === false ) {
			return false;
		}

		// Write header.
		fputcsv( $handle, array( 'Timestamp', 'DateTime', 'Level', 'Message', 'Context', 'SessionID', 'ElapsedTime' ) );

		// Write entries.
		foreach ( $this->entries as $entry ) {
			fputcsv( $handle, array(
				$entry['timestamp'],
				$entry['datetime'],
				$entry['level'],
				$entry['message'],
				json_encode( $entry['context'] ),
				$entry['session_id'],
				$entry['elapsed_time'],
			) );
		}

		fclose( $handle );

		return true;
	}

	/**
	 * Export logs as text.
	 *
	 * @param string $output_file Output file path.
	 * @return bool True if successful.
	 */
	private function export_txt( $output_file ) {
		$content = "Restore Log - Session: {$this->session_id}\n";
		$content .= "Start Time: " . gmdate( 'Y-m-d H:i:s', $this->start_time ) . "\n";
		$content .= "End Time: " . gmdate( 'Y-m-d H:i:s' ) . "\n";
		$content .= "Duration: " . round( microtime( true ) - $this->start_time, 3 ) . " seconds\n";
		$content .= str_repeat( '-', 80 ) . "\n\n";

		foreach ( $this->entries as $entry ) {
			$content .= "[{$entry['datetime']}] [{$entry['level']}] {$entry['message']}\n";

			if ( ! empty( $entry['context'] ) ) {
				$content .= "  Context: " . json_encode( $entry['context'], JSON_PRETTY_PRINT ) . "\n";
			}

			$content .= "  Elapsed: {$entry['elapsed_time']}s\n\n";
		}

		return file_put_contents( $output_file, $content ) !== false;
	}

	/**
	 * Get log entries.
	 *
	 * @param string $level Filter by level.
	 * @return array Log entries.
	 */
	public function get_entries( $level = '' ) {
		if ( empty( $level ) ) {
			return $this->entries;
		}

		return array_filter( $this->entries, function( $entry ) use ( $level ) {
			return $entry['level'] === $level;
		} );
	}

	/**
	 * Get errors.
	 *
	 * @return array Error entries.
	 */
	public function get_errors() {
		return $this->get_entries( 'error' );
	}

	/**
	 * Get warnings.
	 *
	 * @return array Warning entries.
	 */
	public function get_warnings() {
		return $this->get_entries( 'warning' );
	}

	/**
	 * Get steps.
	 *
	 * @return array Step entries.
	 */
	public function get_steps() {
		return $this->get_entries( 'step' );
	}

	/**
	 * Get entry count.
	 *
	 * @param string $level Filter by level.
	 * @return int Entry count.
	 */
	public function get_count( $level = '' ) {
		return count( $this->get_entries( $level ) );
	}

	/**
	 * Get session ID.
	 *
	 * @return string Session ID.
	 */
	public function get_session_id() {
		return $this->session_id;
	}

	/**
	 * Get log file path.
	 *
	 * @return string Log file path.
	 */
	public function get_log_file() {
		return $this->log_file;
	}

	/**
	 * Clear log entries.
	 *
	 * @return void
	 */
	public function clear() {
		$this->entries = array();
	}

	/**
	 * Delete log file.
	 *
	 * @return bool True if successful.
	 */
	public function delete_log_file() {
		if ( file_exists( $this->log_file ) ) {
			return unlink( $this->log_file );
		}

		return true;
	}

	/**
	 * Get log summary.
	 *
	 * @return array Log summary.
	 */
	public function get_summary() {
		return array(
			'session_id' => $this->session_id,
			'total_entries' => count( $this->entries ),
			'error_count' => $this->get_count( 'error' ),
			'warning_count' => $this->get_count( 'warning' ),
			'step_count' => $this->get_count( 'step' ),
			'success_count' => $this->get_count( 'success' ),
			'info_count' => $this->get_count( 'info' ),
			'duration' => round( microtime( true ) - $this->start_time, 3 ),
			'start_time' => $this->start_time,
			'log_file' => $this->log_file,
		);
	}

	/**
	 * Only allow paths inside the plugin data folder; otherwise use the fallback.
	 *
	 * @param string $path     Requested path.
	 * @param string $fallback Path to use when the request is outside the data folder.
	 * @return string
	 */
	private function restrict_to_data_dir( $path, $fallback ) {
		$base = trailingslashit( wp_normalize_path( CRATESHIP_DATA_DIR ) );
		$path = wp_normalize_path( (string) $path );
		if ( 0 !== strpos( $path, $base ) || false !== strpos( $path, '..' ) ) {
			return $fallback;
		}
		return $path;
	}
}
