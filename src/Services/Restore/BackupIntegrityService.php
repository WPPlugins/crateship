<?php
/**
 * BackupIntegrityService
 *
 * Verifies backup integrity using SHA256 checksums.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

use Crateship\Services\Validation\ManifestReader;
use Crateship\Services\Validation\ArchiveValidator;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BackupIntegrityService Class
 */
class BackupIntegrityService {

	/**
	 * Archive file path.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Manifest reader.
	 *
	 * @var ManifestReader
	 */
	private $manifest_reader;

	/**
	 * Archive validator.
	 *
	 * @var ArchiveValidator
	 */
	private $archive_validator;

	/**
	 * Verification results.
	 *
	 * @var array
	 */
	private $verification_results = array();

	/**
	 * Constructor.
	 *
	 * @param string $archive_path Archive file path.
	 */
	public function __construct( $archive_path = '' ) {
		$this->archive_path = $archive_path;
	}

	/**
	 * Set archive path.
	 *
	 * @param string $path Archive file path.
	 * @return void
	 */
	public function set_archive_path( $path ) {
		$this->archive_path = $path;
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
	 * Set archive validator.
	 *
	 * @param ArchiveValidator $validator Archive validator instance.
	 * @return void
	 */
	public function set_archive_validator( $validator ) {
		$this->archive_validator = $validator;
	}

	/**
	 * Verify backup integrity.
	 *
	 * @param array $options Verification options.
	 * @return array Verification results.
	 */
	public function verify( $options = array() ) {
		$defaults = array(
			'verify_sha256' => true,
			'verify_manifest' => true,
			'verify_archive' => true,
			'detect_corruption' => true,
		);

		$options = wp_parse_args( $options, $defaults );

		// Initialize verification results.
		$this->verification_results = array(
			'is_valid' => true,
			'verification_time' => microtime( true ),
			'sha256_valid' => null,
			'manifest_valid' => null,
			'archive_valid' => null,
			'corruption_detected' => false,
			'errors' => array(),
			'warnings' => array(),
		);

		try {
			// Verify SHA256 checksum.
			if ( $options['verify_sha256'] ) {
				$this->verify_sha256();
			}

			// Verify manifest.
			if ( $options['verify_manifest'] ) {
				$this->verify_manifest();
			}

			// Verify archive.
			if ( $options['verify_archive'] ) {
				$this->verify_archive();
			}

			// Detect corruption.
			if ( $options['detect_corruption'] ) {
				$this->detect_corruption();
			}

			// Finalize verification.
			$this->verification_results['is_valid'] = $this->verification_results['sha256_valid'] !== false &&
				$this->verification_results['manifest_valid'] !== false &&
				$this->verification_results['archive_valid'] !== false &&
				! $this->verification_results['corruption_detected'];

			$this->verification_results['verification_time'] = round( microtime( true ) - $this->verification_results['verification_time'], 3 );

			return $this->generate_report();

		} catch ( \Exception $e ) {
			$this->verification_results['is_valid'] = false;
			$this->verification_results['errors'][] = array(
				'type' => 'exception',
				'message' => $e->getMessage(),
			);

			return $this->generate_report();
		}
	}

	/**
	 * Verify SHA256 checksum.
	 *
	 * @return void
	 */
	private function verify_sha256() {
		if ( ! file_exists( $this->archive_path ) ) {
			$this->verification_results['sha256_valid'] = false;
			$this->verification_results['errors'][] = array(
				'type' => 'sha256',
				'message' => 'Archive file does not exist',
			);
			return;
		}

		// Calculate SHA256 of archive.
		$actual_sha256 = hash_file( 'sha256', $this->archive_path );

		if ( $actual_sha256 === false ) {
			$this->verification_results['sha256_valid'] = false;
			$this->verification_results['errors'][] = array(
				'type' => 'sha256',
				'message' => 'Failed to calculate SHA256 checksum',
			);
			return;
		}

		// Get expected SHA256 from manifest.
		$expected_sha256 = null;
		if ( $this->manifest_reader ) {
			$manifest = $this->manifest_reader->get_all();
			$expected_sha256 = isset( $manifest['archive_checksum'] ) ? $manifest['archive_checksum'] : null;
		}

		// Check for checksum file alongside archive.
		$checksum_file = $this->archive_path . '.sha256';
		if ( file_exists( $checksum_file ) ) {
			$checksum_content = file_get_contents( $checksum_file );
			if ( $checksum_content !== false ) {
				$expected_sha256 = trim( $checksum_content );
			}
		}

		if ( $expected_sha256 === null ) {
			$this->verification_results['sha256_valid'] = null;
			$this->verification_results['warnings'][] = array(
				'type' => 'sha256',
				'message' => 'No expected SHA256 checksum found',
				'actual' => $actual_sha256,
			);
			return;
		}

		// Compare checksums.
		if ( $actual_sha256 !== $expected_sha256 ) {
			$this->verification_results['sha256_valid'] = false;
			$this->verification_results['corruption_detected'] = true;
			$this->verification_results['errors'][] = array(
				'type' => 'sha256',
				'message' => 'SHA256 checksum mismatch',
				'expected' => $expected_sha256,
				'actual' => $actual_sha256,
			);
		} else {
			$this->verification_results['sha256_valid'] = true;
		}
	}

	/**
	 * Verify manifest.
	 *
	 * @return void
	 */
	private function verify_manifest() {
		if ( ! $this->manifest_reader ) {
			$this->verification_results['manifest_valid'] = null;
			$this->verification_results['warnings'][] = array(
				'type' => 'manifest',
				'message' => 'No manifest reader provided',
			);
			return;
		}

		// Validate manifest structure.
		$validation = $this->manifest_reader->validate();

		if ( ! $validation['is_valid'] ) {
			$this->verification_results['manifest_valid'] = false;
			foreach ( $validation['errors'] as $error ) {
				$this->verification_results['errors'][] = array(
					'type' => 'manifest',
					'message' => $error,
				);
			}
		} else {
			$this->verification_results['manifest_valid'] = true;
		}

		// Add warnings.
		foreach ( $validation['warnings'] as $warning ) {
			$this->verification_results['warnings'][] = array(
				'type' => 'manifest',
				'message' => $warning,
			);
		}
	}

	/**
	 * Verify archive.
	 *
	 * @return void
	 */
	private function verify_archive() {
		if ( ! $this->archive_validator ) {
			$this->verification_results['archive_valid'] = null;
			$this->verification_results['warnings'][] = array(
				'type' => 'archive',
				'message' => 'No archive validator provided',
			);
			return;
		}

		// Validate archive.
		$validation = $this->archive_validator->validate( $this->archive_path );

		if ( ! $validation['is_valid'] ) {
			$this->verification_results['archive_valid'] = false;
			$this->verification_results['corruption_detected'] = true;
			foreach ( $validation['errors'] as $error ) {
				$this->verification_results['errors'][] = array(
					'type' => 'archive',
					'message' => $error,
				);
			}
		} else {
			$this->verification_results['archive_valid'] = true;
		}

		// Add warnings.
		foreach ( $validation['warnings'] as $warning ) {
			$this->verification_results['warnings'][] = array(
				'type' => 'archive',
				'message' => $warning,
			);
		}
	}

	/**
	 * Detect corruption.
	 *
	 * @return void
	 */
	private function detect_corruption() {
		if ( ! file_exists( $this->archive_path ) ) {
			return;
		}

		// Check file size.
		$file_size = filesize( $this->archive_path );
		if ( $file_size === 0 ) {
			$this->verification_results['corruption_detected'] = true;
			$this->verification_results['errors'][] = array(
				'type' => 'corruption',
				'message' => 'Archive file is empty',
			);
			return;
		}

		// Try to open as ZIP.
		$zip = new \ZipArchive();
		$result = $zip->open( $this->archive_path );

		if ( $result !== true ) {
			$this->verification_results['corruption_detected'] = true;
			$this->verification_results['errors'][] = array(
				'type' => 'corruption',
				'message' => 'Archive is corrupted or not a valid ZIP file',
				'zip_error' => $result,
			);
			return;
		}

		// Check for required files.
		$required_files = array( 'manifest.json', 'database.json' );
		foreach ( $required_files as $required_file ) {
			$index = $zip->locateName( $required_file );
			if ( $index === false ) {
				$this->verification_results['corruption_detected'] = true;
				$this->verification_results['errors'][] = array(
					'type' => 'corruption',
					'message' => sprintf( 'Required file missing: %s', $required_file ),
				);
			}
		}

		$zip->close();

		// Check for partial downloads.
		if ( $this->is_partial_download() ) {
			$this->verification_results['corruption_detected'] = true;
			$this->verification_results['errors'][] = array(
				'type' => 'corruption',
				'message' => 'Archive appears to be a partial download',
			);
		}
	}

	/**
	 * Check if archive is a partial download.
	 *
	 * @return bool True if partial download.
	 */
	private function is_partial_download() {
		// Check for common partial download indicators.
		$partial_indicators = array(
			'.part',
			'.tmp',
			'.download',
			'.incomplete',
		);

		foreach ( $partial_indicators as $indicator ) {
			if ( substr( $this->archive_path, -strlen( $indicator ) ) === $indicator ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Generate verification report.
	 *
	 * @return array Verification report.
	 */
	private function generate_report() {
		return array(
			'is_valid' => $this->verification_results['is_valid'],
			'summary' => array(
				'sha256_valid' => $this->verification_results['sha256_valid'],
				'manifest_valid' => $this->verification_results['manifest_valid'],
				'archive_valid' => $this->verification_results['archive_valid'],
				'corruption_detected' => $this->verification_results['corruption_detected'],
				'errors_count' => count( $this->verification_results['errors'] ),
				'warnings_count' => count( $this->verification_results['warnings'] ),
				'verification_time' => $this->verification_results['verification_time'],
			),
			'details' => array(
				'errors' => $this->verification_results['errors'],
				'warnings' => $this->verification_results['warnings'],
			),
			'archive_path' => $this->archive_path,
		);
	}

	/**
	 * Calculate SHA256 of file.
	 *
	 * @param string $file_path File path.
	 * @return string|false SHA256 hash or false on failure.
	 */
	public function calculate_sha256( $file_path ) {
		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		return hash_file( 'sha256', $file_path );
	}

	/**
	 * Verify SHA256 against expected value.
	 *
	 * @param string $file_path File path.
	 * @param string $expected_sha256 Expected SHA256.
	 * @return bool True if valid.
	 */
	public function verify_sha256_against( $file_path, $expected_sha256 ) {
		$actual_sha256 = $this->calculate_sha256( $file_path );

		if ( $actual_sha256 === false ) {
			return false;
		}

		return $actual_sha256 === $expected_sha256;
	}

	/**
	 * Get verification results.
	 *
	 * @return array Verification results.
	 */
	public function get_verification_results() {
		return $this->verification_results;
	}

	/**
	 * Reset verification results.
	 *
	 * @return void
	 */
	public function reset() {
		$this->verification_results = array();
	}

	/**
	 * Get archive path.
	 *
	 * @return string Archive path.
	 */
	public function get_archive_path() {
		return $this->archive_path;
	}
}
