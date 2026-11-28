<?php
/**
 * RestoreValidator
 *
 * Validates extracted files before restore.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

use Crateship\Services\Validation\ManifestReader;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RestoreValidator Class
 */
class RestoreValidator {

	/**
	 * Extracted directory path.
	 *
	 * @var string
	 */
	private $extracted_dir;

	/**
	 * Manifest reader.
	 *
	 * @var ManifestReader
	 */
	private $manifest_reader;

	/**
	 * Validation results.
	 *
	 * @var array
	 */
	private $validation_results = array();

	/**
	 * Expected file list from manifest.
	 *
	 * @var array
	 */
	private $expected_files = array();

	/**
	 * Actual file list from extraction.
	 *
	 * @var array
	 */
	private $actual_files = array();

	/**
	 * Constructor.
	 *
	 * @param string $extracted_dir Extracted directory path.
	 */
	public function __construct( $extracted_dir = '' ) {
		$this->extracted_dir = $extracted_dir;
	}

	/**
	 * Set extracted directory.
	 *
	 * @param string $dir Extracted directory path.
	 * @return void
	 */
	public function set_extracted_dir( $dir ) {
		$this->extracted_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set manifest reader.
	 *
	 * @param ManifestReader $reader Manifest reader instance.
	 * @return void
	 */
	public function set_manifest_reader( $reader ) {
		$this->manifest_reader = $reader;
	}

	/**
	 * Validate extraction.
	 *
	 * @param array $options Validation options.
	 * @return array Validation report.
	 */
	public function validate( $options = array() ) {
		$defaults = array(
			'check_checksums' => true,
			'check_structure' => true,
			'check_missing_files' => true,
		);

		$options = wp_parse_args( $options, $defaults );

		// Initialize validation results.
		$this->validation_results = array(
			'is_valid' => true,
			'validation_time' => microtime( true ),
			'files_verified' => 0,
			'files_failed' => 0,
			'missing_files' => array(),
			'checksum_mismatches' => array(),
			'structure_issues' => array(),
			'warnings' => array(),
		);

		// Load expected files from manifest.
		$this->load_expected_files();

		// Scan actual files.
		$this->scan_actual_files();

		// Verify extracted files.
		$this->verify_extracted_files( $options );

		// Compare manifest checksums.
		if ( $options['check_checksums'] ) {
			$this->compare_manifest_checksums();
		}

		// Detect missing files.
		if ( $options['check_missing_files'] ) {
			$this->detect_missing_files();
		}

		// Validate directory structure.
		if ( $options['check_structure'] ) {
			$this->validate_directory_structure();
		}

		// Finalize validation.
		$this->validation_results['is_valid'] = empty( $this->validation_results['missing_files'] ) &&
			empty( $this->validation_results['checksum_mismatches'] ) &&
			empty( $this->validation_results['structure_issues'] );

		$this->validation_results['validation_time'] = round( microtime( true ) - $this->validation_results['validation_time'], 3 );

		return $this->generate_report();
	}

	/**
	 * Load expected files from manifest.
	 *
	 * @return void
	 */
	private function load_expected_files() {
		$this->expected_files = array();

		if ( ! $this->manifest_reader ) {
			return;
		}

		// Try to get file list from manifest.
		$manifest = $this->manifest_reader->get_all();

		if ( isset( $manifest['files'] ) && is_array( $manifest['files'] ) ) {
			$this->expected_files = $manifest['files'];
		}

		// Also check for file list in metadata.
		if ( isset( $manifest['metadata']['file_list'] ) && is_array( $manifest['metadata']['file_list'] ) ) {
			$this->expected_files = array_merge( $this->expected_files, $manifest['metadata']['file_list'] );
		}
	}

	/**
	 * Scan actual files from extraction.
	 *
	 * @return void
	 */
	private function scan_actual_files() {
		$this->actual_files = array();

		if ( ! is_dir( $this->extracted_dir ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->extracted_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$relative_path = substr( $item->getPathname(), strlen( $this->extracted_dir ) + 1 );

			$this->actual_files[ $relative_path ] = array(
				'path' => $item->getPathname(),
				'relative_path' => $relative_path,
				'is_dir' => $item->isDir(),
				'size' => $item->isFile() ? $item->getSize() : 0,
				'mtime' => $item->getMTime(),
			);
		}
	}

	/**
	 * Verify extracted files.
	 *
	 * @param array $options Validation options.
	 * @return void
	 */
	private function verify_extracted_files( $options ) {
		foreach ( $this->actual_files as $relative_path => $file_info ) {
			// Check if file exists.
			if ( ! file_exists( $file_info['path'] ) ) {
				$this->validation_results['files_failed']++;
				$this->validation_results['structure_issues'][] = array(
					'type' => 'file_not_found',
					'path' => $relative_path,
				);
				continue;
			}

			// Check if readable.
			if ( ! is_readable( $file_info['path'] ) ) {
				$this->validation_results['files_failed']++;
				$this->validation_results['structure_issues'][] = array(
					'type' => 'file_not_readable',
					'path' => $relative_path,
				);
				continue;
			}

			$this->validation_results['files_verified']++;
		}
	}

	/**
	 * Compare manifest checksums.
	 *
	 * @return void
	 */
	private function compare_manifest_checksums() {
		if ( ! $this->manifest_reader ) {
			return;
		}

		$manifest_checksum = $this->manifest_reader->get_archive_checksum();
		$checksum_algorithm = $this->manifest_reader->get_checksum_algorithm();

		if ( empty( $manifest_checksum ) ) {
			$this->validation_results['warnings'][] = 'No checksum found in manifest';
			return;
		}

		// Calculate checksum of extracted directory.
		$actual_checksum = $this->calculate_directory_checksum( $checksum_algorithm );

		if ( $actual_checksum === false ) {
			$this->validation_results['warnings'][] = 'Failed to calculate directory checksum';
			return;
		}

		// Compare checksums.
		if ( $actual_checksum !== $manifest_checksum ) {
			$this->validation_results['is_valid'] = false;
			$this->validation_results['checksum_mismatches'][] = array(
				'expected' => $manifest_checksum,
				'actual' => $actual_checksum,
				'algorithm' => $checksum_algorithm,
			);
		}
	}

	/**
	 * Calculate directory checksum.
	 *
	 * @param string $algorithm Checksum algorithm.
	 * @return string|false Checksum or false on failure.
	 */
	private function calculate_directory_checksum( $algorithm = 'md5' ) {
		if ( ! is_dir( $this->extracted_dir ) ) {
			return false;
		}

		$hash = '';
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->extracted_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isFile() ) {
				$file_hash = hash_file( $algorithm, $item->getPathname() );
				if ( $file_hash !== false ) {
					$hash .= $file_hash . $item->getMTime();
				}
			}
		}

		return hash( $algorithm, $hash );
	}

	/**
	 * Detect missing files.
	 *
	 * @return void
	 */
	private function detect_missing_files() {
		if ( empty( $this->expected_files ) ) {
			return;
		}

		foreach ( $this->expected_files as $file_info ) {
			$file_path = isset( $file_info['path'] ) ? $file_info['path'] : '';

			if ( empty( $file_path ) ) {
				continue;
			}

			$full_path = $this->extracted_dir . '/' . $file_path;

			if ( ! file_exists( $full_path ) ) {
				$this->validation_results['is_valid'] = false;
				$this->validation_results['missing_files'][] = array(
					'path' => $file_path,
					'expected_size' => isset( $file_info['size'] ) ? $file_info['size'] : 0,
				);
			}
		}
	}

	/**
	 * Validate directory structure.
	 *
	 * @return void
	 */
	private function validate_directory_structure() {
		$expected_directories = array(
			'files/',
			'uploads/',
			'themes/',
			'plugins/',
		);

		foreach ( $expected_directories as $dir ) {
			$full_path = $this->extracted_dir . '/' . $dir;

			if ( ! is_dir( $full_path ) ) {
				$this->validation_results['warnings'][] = sprintf( 'Expected directory not found: %s', $dir );
			}
		}

		// Check for required files.
		$required_files = array(
			'database.json',
			'manifest.json',
		);

		foreach ( $required_files as $file ) {
			$full_path = $this->extracted_dir . '/' . $file;

			if ( ! file_exists( $full_path ) ) {
				$this->validation_results['is_valid'] = false;
				$this->validation_results['structure_issues'][] = array(
					'type' => 'required_file_missing',
					'path' => $file,
				);
			}
		}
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
				'files_verified' => $this->validation_results['files_verified'],
				'files_failed' => $this->validation_results['files_failed'],
				'missing_files_count' => count( $this->validation_results['missing_files'] ),
				'checksum_mismatches_count' => count( $this->validation_results['checksum_mismatches'] ),
				'structure_issues_count' => count( $this->validation_results['structure_issues'] ),
				'warnings_count' => count( $this->validation_results['warnings'] ),
				'validation_time' => $this->validation_results['validation_time'],
			),
			'details' => array(
				'missing_files' => $this->validation_results['missing_files'],
				'checksum_mismatches' => $this->validation_results['checksum_mismatches'],
				'structure_issues' => $this->validation_results['structure_issues'],
				'warnings' => $this->validation_results['warnings'],
			),
			'extracted_dir' => $this->extracted_dir,
		);
	}

	/**
	 * Get expected files.
	 *
	 * @return array Expected files.
	 */
	public function get_expected_files() {
		return $this->expected_files;
	}

	/**
	 * Get actual files.
	 *
	 * @return array Actual files.
	 */
	public function get_actual_files() {
		return $this->actual_files;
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
	 * Reset state.
	 *
	 * @return void
	 */
	public function reset() {
		$this->validation_results = array();
		$this->expected_files = array();
		$this->actual_files = array();
	}

	/**
	 * Get extracted directory.
	 *
	 * @return string Extracted directory.
	 */
	public function get_extracted_dir() {
		return $this->extracted_dir;
	}
}
