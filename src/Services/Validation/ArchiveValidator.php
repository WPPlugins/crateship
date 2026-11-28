<?php
/**
 * ArchiveValidator
 *
 * Validates ZIP archive integrity and structure without extraction.
 *
 * @package Crateship\Services\Validation
 */

namespace Crateship\Services\Validation;

use Crateship\Exceptions\ValidationException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ArchiveValidator Class
 */
class ArchiveValidator {

	/**
	 * Required files in archive.
	 *
	 * @var array
	 */
	private $required_files = array(
		'database.sql',
	);

	/**
	 * Optional but expected files.
	 *
	 * @var array
	 */
	private $expected_files = array(
		'manifest.json',
		'files/',
	);

	/**
	 * Validation results.
	 *
	 * @var array
	 */
	private $validation_results = array();

	/**
	 * Archive path.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Initialize validation results.
		$this->validation_results = array(
			'is_valid' => false,
			'errors' => array(),
			'warnings' => array(),
			'files_found' => array(),
			'files_missing' => array(),
			'manifest' => null,
			'archive_info' => array(),
		);
	}

	/**
	 * Validate archive.
	 *
	 * @param string $archive_path Path to ZIP archive.
	 * @return array Validation results.
	 * @throws ValidationException If validation fails critically.
	 */
	public function validate( $archive_path ) {
		$this->archive_path = $archive_path;

		// Reset validation results.
		$this->reset_results();

		// Check if file exists.
		if ( ! file_exists( $archive_path ) ) {
			$this->add_error( 'Archive file does not exist.' );
			return $this->validation_results;
		}

		// Check if file is readable.
		if ( ! is_readable( $archive_path ) ) {
			$this->add_error( 'Archive file is not readable.' );
			return $this->validation_results;
		}

		// Check file extension.
		if ( ! $this->validate_extension( $archive_path ) ) {
			$this->add_error( 'Invalid file extension. Only ZIP files are allowed.' );
			return $this->validation_results;
		}

		// Check if ZipArchive is available.
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->add_error( 'ZipArchive class not available.' );
			return $this->validation_results;
		}

		// Open archive.
		$zip = new \ZipArchive();
		$result = $zip->open( $archive_path );

		if ( $result !== true ) {
			$this->add_error( $this->get_zip_error_message( $result ) );
			return $this->validation_results;
		}

		// Validate ZIP integrity.
		$this->validate_zip_integrity( $zip );

		// Get archive contents.
		$files = $this->get_archive_contents( $zip );
		$this->validation_results['files_found'] = $files;

		// Check required files.
		$this->check_required_files( $files );

		// Verify manifest if present.
		if ( in_array( 'manifest.json', $files, true ) ) {
			$this->verify_manifest( $zip );
		} else {
			$this->add_warning( 'manifest.json not found in archive.' );
		}

		// Check expected files.
		$this->check_expected_files( $files );

		// Collect archive info.
		$this->collect_archive_info( $zip );

		// Close archive.
		$zip->close();

		// Determine overall validity.
		$this->validation_results['is_valid'] = empty( $this->validation_results['errors'] );

		return $this->validation_results;
	}

	/**
	 * Validate ZIP integrity.
	 *
	 * @param \ZipArchive $zip ZipArchive instance.
	 * @return void
	 */
	private function validate_zip_integrity( $zip ) {
		// Check for corrupted files.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );

			if ( $stat === false ) {
				$this->add_error( sprintf( 'Failed to read file at index %d.', $i ) );
				continue;
			}

			// Check CRC for files (not directories).
			if ( substr( $stat['name'], -1 ) !== '/' ) {
				if ( $zip->getStream( $stat['name'] ) === false ) {
					$this->add_error( sprintf( 'File is corrupted: %s', $stat['name'] ) );
				}
			}
		}

		// Check for ZIP consistency.
		if ( ! $zip->unchangeAll() ) {
			$this->add_error( 'Archive consistency check failed.' );
		}
	}

	/**
	 * Verify manifest.json.
	 *
	 * @param \ZipArchive $zip ZipArchive instance.
	 * @return void
	 */
	private function verify_manifest( $zip ) {
		$manifest_content = $zip->getFromName( 'manifest.json' );

		if ( $manifest_content === false ) {
			$this->add_error( 'Failed to read manifest.json from archive.' );
			return;
		}

		$manifest = json_decode( $manifest_content, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$this->add_error( sprintf( 'Invalid JSON in manifest.json: %s', json_last_error_msg() ) );
			return;
		}

		// Validate manifest structure.
		if ( ! is_array( $manifest ) ) {
			$this->add_error( 'manifest.json must contain a JSON object.' );
			return;
		}

		// Check required manifest fields.
		$required_fields = array( 'version', 'created_at', 'type' );
		foreach ( $required_fields as $field ) {
			if ( ! isset( $manifest[ $field ] ) ) {
				$this->add_warning( sprintf( 'Missing required field in manifest.json: %s', $field ) );
			}
		}

		// Validate version format.
		if ( isset( $manifest['version'] ) ) {
			if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $manifest['version'] ) ) {
				$this->add_warning( 'Invalid version format in manifest.json. Expected: X.Y.Z' );
			}
		}

		// Validate type.
		if ( isset( $manifest['type'] ) ) {
			$valid_types = array( 'export', 'backup', 'migration' );
			if ( ! in_array( $manifest['type'], $valid_types, true ) ) {
				$this->add_warning( sprintf( 'Invalid type in manifest.json: %s. Expected one of: %s',
					$manifest['type'],
					implode( ', ', $valid_types )
				) );
			}
		}

		// Store manifest in results.
		$this->validation_results['manifest'] = $manifest;
	}

	/**
	 * Check required files.
	 *
	 * @param array $files Files in archive.
	 * @return void
	 */
	private function check_required_files( $files ) {
		foreach ( $this->required_files as $required_file ) {
			if ( ! in_array( $required_file, $files, true ) ) {
				$this->add_error( sprintf( 'Required file missing: %s', $required_file ) );
				$this->validation_results['files_missing'][] = $required_file;
			}
		}
	}

	/**
	 * Check expected files.
	 *
	 * @param array $files Files in archive.
	 * @return void
	 */
	private function check_expected_files( $files ) {
		foreach ( $this->expected_files as $expected_file ) {
			// Check for exact match or directory.
			$found = false;
			foreach ( $files as $file ) {
				if ( $file === $expected_file || strpos( $file, $expected_file ) === 0 ) {
					$found = true;
					break;
				}
			}

			if ( ! $found ) {
				$this->add_warning( sprintf( 'Expected file/directory not found: %s', $expected_file ) );
			}
		}
	}

	/**
	 * Get archive contents.
	 *
	 * @param \ZipArchive $zip ZipArchive instance.
	 * @return array List of files in archive.
	 */
	private function get_archive_contents( $zip ) {
		$files = array();

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$files[] = $zip->getNameIndex( $i );
		}

		return $files;
	}

	/**
	 * Collect archive information.
	 *
	 * @param \ZipArchive $zip ZipArchive instance.
	 * @return void
	 */
	private function collect_archive_info( $zip ) {
		$this->validation_results['archive_info'] = array(
			'file_count' => $zip->numFiles,
			'file_size' => filesize( $this->archive_path ),
			'comment' => $zip->getArchiveComment(),
		);
	}

	/**
	 * Validate file extension.
	 *
	 * @param string $file_path File path.
	 * @return bool True if valid.
	 */
	private function validate_extension( $file_path ) {
		$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
		return $extension === 'zip';
	}

	/**
	 * Get ZIP error message.
	 *
	 * @param int $code ZipArchive error code.
	 * @return string Error message.
	 */
	private function get_zip_error_message( $code ) {
		$messages = array(
			\ZipArchive::ER_NOENT => 'No such file.',
			\ZipArchive::ER_OPEN => 'Failed to open file.',
			\ZipArchive::ER_READ => 'Read error.',
			\ZipArchive::ER_WRITE => 'Write error.',
			\ZipArchive::ER_CRC => 'CRC error.',
			\ZipArchive::ER_ZIPFILE => 'Not a valid ZIP file.',
			\ZipArchive::ER_NOZIP => 'No ZIP file.',
			\ZipArchive::ER_INCONS => 'ZIP archive inconsistent.',
			\ZipArchive::ER_REMOVE => 'Can\'t remove file.',
			\ZipArchive::ER_DELETED => 'Entry has been deleted.',
			\ZipArchive::ER_ENCR => 'Encryption error.',
			\ZipArchive::ER_RDONLY => 'Read-only error.',
			\ZipArchive::ER_NOPASSWD => 'No password provided.',
			\ZipArchive::ER_WRONGPASSWD => 'Wrong password provided.',
			\ZipArchive::ER_MEMORY => 'Memory allocation error.',
			\ZipArchive::ER_CHANGED => 'File has been changed.',
			\ZipArchive::ER_COMPNOTSUPP => 'Compression method not supported.',
			\ZipArchive::ER_EOF => 'Premature EOF.',
			\ZipArchive::ER_INVAL => 'Invalid argument.',
			\ZipArchive::ER_NOZIP => 'Not a ZIP archive.',
			\ZipArchive::ER_INTERNAL => 'Internal error.',
			\ZipArchive::ER_INCONS => 'Zip archive inconsistent.',
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : sprintf( 'Unknown error code: %d', $code );
	}

	/**
	 * Add error to validation results.
	 *
	 * @param string $message Error message.
	 * @return void
	 */
	private function add_error( $message ) {
		$this->validation_results['errors'][] = $message;
	}

	/**
	 * Add warning to validation results.
	 *
	 * @param string $message Warning message.
	 * @return void
	 */
	private function add_warning( $message ) {
		$this->validation_results['warnings'][] = $message;
	}

	/**
	 * Reset validation results.
	 *
	 * @return void
	 */
	private function reset_results() {
		$this->validation_results = array(
			'is_valid' => false,
			'errors' => array(),
			'warnings' => array(),
			'files_found' => array(),
			'files_missing' => array(),
			'manifest' => null,
			'archive_info' => array(),
		);
	}

	/**
	 * Set required files.
	 *
	 * @param array $files Required files list.
	 * @return void
	 */
	public function set_required_files( $files ) {
		$this->required_files = $files;
	}

	/**
	 * Set expected files.
	 *
	 * @param array $files Expected files list.
	 * @return void
	 */
	public function set_expected_files( $files ) {
		$this->expected_files = $files;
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
	 * Check if archive is valid.
	 *
	 * @param string $archive_path Archive path.
	 * @return bool True if valid.
	 */
	public function is_valid( $archive_path ) {
		$results = $this->validate( $archive_path );
		return $results['is_valid'];
	}

	/**
	 * Get archive file list.
	 *
	 * @param string $archive_path Archive path.
	 * @return array File list.
	 */
	public function get_file_list( $archive_path ) {
		if ( ! file_exists( $archive_path ) ) {
			return array();
		}

		$zip = new \ZipArchive();
		$result = $zip->open( $archive_path );

		if ( $result !== true ) {
			return array();
		}

		$files = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			$files[] = array(
				'name' => $stat['name'],
				'size' => $stat['size'],
				'compressed_size' => $stat['comp_size'],
				'crc' => $stat['crc'],
				'method' => $stat['comp_method'],
				'time' => $stat['mtime'],
			);
		}

		$zip->close();

		return $files;
	}

	/**
	 * Get archive size.
	 *
	 * @param string $archive_path Archive path.
	 * @return int Size in bytes.
	 */
	public function get_archive_size( $archive_path ) {
		if ( ! file_exists( $archive_path ) ) {
			return 0;
		}

		return filesize( $archive_path );
	}

	/**
	 * Check if archive is encrypted.
	 *
	 * @param string $archive_path Archive path.
	 * @return bool True if encrypted.
	 */
	public function is_encrypted( $archive_path ) {
		if ( ! file_exists( $archive_path ) ) {
			return false;
		}

		$zip = new \ZipArchive();
		$result = $zip->open( $archive_path );

		if ( $result !== true ) {
			return false;
		}

		// Check if any file is encrypted.
		$encrypted = false;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( isset( $stat['encryption_method'] ) && $stat['encryption_method'] !== 0 ) {
				$encrypted = true;
				break;
			}
		}

		$zip->close();

		return $encrypted;
	}
}
