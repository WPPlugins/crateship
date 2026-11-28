<?php
/**
 * ManifestReader
 *
 * Reads metadata from manifest.json files.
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
 * ManifestReader Class
 */
class ManifestReader {

	/**
	 * Manifest data.
	 *
	 * @var array
	 */
	private $manifest = array();

	/**
	 * Manifest file path.
	 *
	 * @var string
	 */
	private $manifest_path;

	/**
	 * Constructor.
	 *
	 * @param string $manifest_path Path to manifest.json file.
	 */
	public function __construct( $manifest_path = '' ) {
		$this->manifest_path = $manifest_path;
		if ( ! empty( $manifest_path ) ) {
			$this->load( $manifest_path );
		}
	}

	/**
	 * Load manifest from file.
	 *
	 * @param string $manifest_path Path to manifest.json file.
	 * @return bool True if loaded successfully.
	 * @throws ValidationException If file cannot be read or parsed.
	 */
	public function load( $manifest_path ) {
		$this->manifest_path = $manifest_path;

		if ( ! file_exists( $manifest_path ) ) {
			throw new ValidationException( sprintf( 'Manifest file does not exist: %s', $manifest_path ), 4001 );
		}

		if ( ! is_readable( $manifest_path ) ) {
			throw new ValidationException( sprintf( 'Manifest file is not readable: %s', $manifest_path ), 4001 );
		}

		$content = file_get_contents( $manifest_path );
		if ( $content === false ) {
			throw new ValidationException( sprintf( 'Failed to read manifest file: %s', $manifest_path ), 4001 );
		}

		$this->manifest = json_decode( $content, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new ValidationException(
				sprintf( 'Invalid JSON in manifest file: %s - %s', $manifest_path, json_last_error_msg() ),
				4002
			);
		}

		if ( ! is_array( $this->manifest ) ) {
			throw new ValidationException( sprintf( 'Manifest must be a JSON object: %s', $manifest_path ), 4002 );
		}

		return true;
	}

	/**
	 * Load manifest from array.
	 *
	 * @param array $manifest_data Manifest data.
	 * @return void
	 */
	public function load_from_array( $manifest_data ) {
		if ( ! is_array( $manifest_data ) ) {
			throw new ValidationException( 'Manifest data must be an array.', 4002 );
		}

		$this->manifest = $manifest_data;
	}

	/**
	 * Get WordPress version.
	 *
	 * @return string WordPress version.
	 */
	public function get_wordpress_version() {
		return $this->get_field( 'wordpress_version', '' );
	}

	/**
	 * Get PHP version.
	 *
	 * @return string PHP version.
	 */
	public function get_php_version() {
		return $this->get_field( 'php_version', '' );
	}

	/**
	 * Get plugin version.
	 *
	 * @return string Plugin version.
	 */
	public function get_plugin_version() {
		return $this->get_field( 'plugin_version', '' );
	}

	/**
	 * Get site URL.
	 *
	 * @return string Site URL.
	 */
	public function get_site_url() {
		return $this->get_field( 'site_url', '' );
	}

	/**
	 * Get home URL.
	 *
	 * @return string Home URL.
	 */
	public function get_home_url() {
		return $this->get_field( 'home_url', '' );
	}

	/**
	 * Get backup date.
	 *
	 * @return string Backup date.
	 */
	public function get_backup_date() {
		return $this->get_field( 'backup_date', '' );
	}

	/**
	 * Get backup timestamp.
	 *
	 * @return int Backup timestamp.
	 */
	public function get_backup_timestamp() {
		$date = $this->get_field( 'backup_date', '' );
		if ( empty( $date ) ) {
			return 0;
		}

		return strtotime( $date );
	}

	/**
	 * Get archive checksum.
	 *
	 * @return string Archive checksum (MD5).
	 */
	public function get_archive_checksum() {
		return $this->get_field( 'archive_checksum', '' );
	}

	/**
	 * Get archive checksum algorithm.
	 *
	 * @return string Checksum algorithm (md5, sha1, sha256).
	 */
	public function get_checksum_algorithm() {
		return $this->get_field( 'checksum_algorithm', 'md5' );
	}

	/**
	 * Get manifest version.
	 *
	 * @return string Manifest version.
	 */
	public function get_version() {
		return $this->get_field( 'version', '' );
	}

	/**
	 * Get archive type.
	 *
	 * @return string Archive type (export, backup, migration).
	 */
	public function get_type() {
		return $this->get_field( 'type', '' );
	}

	/**
	 * Get database size.
	 *
	 * @return int Database size in bytes.
	 */
	public function get_database_size() {
		return (int) $this->get_field( 'database_size', 0 );
	}

	/**
	 * Get files size.
	 *
	 * @return int Files size in bytes.
	 */
	public function get_files_size() {
		return (int) $this->get_field( 'files_size', 0 );
	}

	/**
	 * Get total archive size.
	 *
	 * @return int Total size in bytes.
	 */
	public function get_total_size() {
		return $this->get_database_size() + $this->get_files_size();
	}

	/**
	 * Get table count.
	 *
	 * @return int Number of tables.
	 */
	public function get_table_count() {
		return (int) $this->get_field( 'table_count', 0 );
	}

	/**
	 * Get file count.
	 *
	 * @return int Number of files.
	 */
	public function get_file_count() {
		return (int) $this->get_field( 'file_count', 0 );
	}

	/**
	 * Get included plugins.
	 *
	 * @return array List of included plugins.
	 */
	public function get_included_plugins() {
		return $this->get_field( 'included_plugins', array() );
	}

	/**
	 * Get included themes.
	 *
	 * @return array List of included themes.
	 */
	public function get_included_themes() {
		return $this->get_field( 'included_themes', array() );
	}

	/**
	 * Get excluded tables.
	 *
	 * @return array List of excluded tables.
	 */
	public function get_excluded_tables() {
		return $this->get_field( 'excluded_tables', array() );
	}

	/**
	 * Get excluded files.
	 *
	 * @return array List of excluded files/directories.
	 */
	public function get_excluded_files() {
		return $this->get_field( 'excluded_files', array() );
	}

	/**
	 * Get export options.
	 *
	 * @return array Export options used.
	 */
	public function get_export_options() {
		return $this->get_field( 'export_options', array() );
	}

	/**
	 * Get creator.
	 *
	 * @return string Creator information.
	 */
	public function get_creator() {
		return $this->get_field( 'creator', '' );
	}

	/**
	 * Get description.
	 *
	 * @return string Archive description.
	 */
	public function get_description() {
		return $this->get_field( 'description', '' );
	}

	/**
	 * Get custom metadata.
	 *
	 * @param string $key Metadata key.
	 * @param mixed  $default Default value.
	 * @return mixed Metadata value.
	 */
	public function get_custom( $key, $default = null ) {
		return $this->get_field( $key, $default );
	}

	/**
	 * Get all metadata.
	 *
	 * @return array All manifest data.
	 */
	public function get_all() {
		return $this->manifest;
	}

	/**
	 * Get field from manifest.
	 *
	 * @param string $field Field name.
	 * @param mixed  $default Default value.
	 * @return mixed Field value.
	 */
	private function get_field( $field, $default = null ) {
		if ( ! is_array( $this->manifest ) ) {
			return $default;
		}

		return isset( $this->manifest[ $field ] ) ? $this->manifest[ $field ] : $default;
	}

	/**
	 * Validate manifest structure.
	 *
	 * @return array Validation results.
	 */
	public function validate() {
		$errors = array();
		$warnings = array();

		// Check required fields.
		$required_fields = array(
			'version',
			'type',
			'backup_date',
			'wordpress_version',
			'php_version',
		);

		foreach ( $required_fields as $field ) {
			if ( ! isset( $this->manifest[ $field ] ) || empty( $this->manifest[ $field ] ) ) {
				$errors[] = sprintf( 'Required field missing: %s', $field );
			}
		}

		// Validate version format.
		if ( isset( $this->manifest['version'] ) ) {
			if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $this->manifest['version'] ) ) {
				$warnings[] = 'Invalid version format. Expected: X.Y.Z';
			}
		}

		// Validate type.
		if ( isset( $this->manifest['type'] ) ) {
			$valid_types = array( 'export', 'backup', 'migration' );
			if ( ! in_array( $this->manifest['type'], $valid_types, true ) ) {
				$errors[] = sprintf( 'Invalid type: %s. Expected one of: %s',
					$this->manifest['type'],
					implode( ', ', $valid_types )
				);
			}
		}

		// Validate WordPress version.
		if ( isset( $this->manifest['wordpress_version'] ) ) {
			if ( ! preg_match( '/^\d+\.\d+(\.\d+)?$/', $this->manifest['wordpress_version'] ) ) {
				$warnings[] = 'Invalid WordPress version format.';
			}
		}

		// Validate PHP version.
		if ( isset( $this->manifest['php_version'] ) ) {
			if ( ! preg_match( '/^\d+\.\d+(\.\d+)?$/', $this->manifest['php_version'] ) ) {
				$warnings[] = 'Invalid PHP version format.';
			}
		}

		// Validate backup date.
		if ( isset( $this->manifest['backup_date'] ) ) {
			$timestamp = strtotime( $this->manifest['backup_date'] );
			if ( $timestamp === false ) {
				$errors[] = 'Invalid backup date format.';
			}
		}

		// Validate checksum format.
		if ( isset( $this->manifest['archive_checksum'] ) ) {
			$checksum = $this->manifest['archive_checksum'];
			$algorithm = isset( $this->manifest['checksum_algorithm'] ) ? $this->manifest['checksum_algorithm'] : 'md5';

			switch ( $algorithm ) {
				case 'md5':
					if ( ! preg_match( '/^[a-f0-9]{32}$/', $checksum ) ) {
						$warnings[] = 'Invalid MD5 checksum format.';
					}
					break;
				case 'sha1':
					if ( ! preg_match( '/^[a-f0-9]{40}$/', $checksum ) ) {
						$warnings[] = 'Invalid SHA1 checksum format.';
					}
					break;
				case 'sha256':
					if ( ! preg_match( '/^[a-f0-9]{64}$/', $checksum ) ) {
						$warnings[] = 'Invalid SHA256 checksum format.';
					}
					break;
			}
		}

		return array(
			'is_valid' => empty( $errors ),
			'errors' => $errors,
			'warnings' => $warnings,
		);
	}

	/**
	 * Check compatibility with current environment.
	 *
	 * @return array Compatibility results.
	 */
	public function check_compatibility() {
		$results = array(
			'compatible' => true,
			'issues' => array(),
		);

		// Check WordPress version.
		$wp_version = $this->get_wordpress_version();
		if ( ! empty( $wp_version ) ) {
			$current_wp_version = get_bloginfo( 'version' );
			if ( version_compare( $current_wp_version, $wp_version, '<' ) ) {
				$results['issues'][] = array(
					'type' => 'warning',
					'message' => sprintf( 'Current WordPress version (%s) is older than backup version (%s).',
						$current_wp_version,
						$wp_version
					),
				);
			}
		}

		// Check PHP version.
		$php_version = $this->get_php_version();
		if ( ! empty( $php_version ) ) {
			$current_php_version = PHP_VERSION;
			if ( version_compare( $current_php_version, $php_version, '<' ) ) {
				$results['compatible'] = false;
				$results['issues'][] = array(
					'type' => 'error',
					'message' => sprintf( 'Current PHP version (%s) is older than backup version (%s).',
						$current_php_version,
						$php_version
					),
				);
			}
		}

		// Check site URL.
		$site_url = $this->get_site_url();
		if ( ! empty( $site_url ) ) {
			$current_site_url = get_site_url();
			if ( $site_url !== $current_site_url ) {
				$results['issues'][] = array(
					'type' => 'info',
					'message' => sprintf( 'Site URL differs. Backup: %s, Current: %s',
						$site_url,
						$current_site_url
					),
				);
			}
		}

		return $results;
	}

	/**
	 * Get manifest path.
	 *
	 * @return string
	 */
	public function get_manifest_path() {
		return $this->manifest_path;
	}

	/**
	 * Check if manifest is loaded.
	 *
	 * @return bool True if loaded.
	 */
	public function is_loaded() {
		return ! empty( $this->manifest );
	}

	/**
	 * Reset manifest data.
	 *
	 * @return void
	 */
	public function reset() {
		$this->manifest = array();
		$this->manifest_path = '';
	}
}
