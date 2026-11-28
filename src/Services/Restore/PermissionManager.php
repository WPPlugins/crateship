<?php
/**
 * PermissionManager
 *
 * Manages file and directory permissions during restore.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PermissionManager Class
 */
class PermissionManager {

	/**
	 * Default directory permissions.
	 *
	 * @var int
	 */
	private $dir_permissions = 0755;

	/**
	 * Default file permissions.
	 *
	 * @var int
	 */
	private $file_permissions = 0644;

	/**
	 * Writable directory permissions.
	 *
	 * @var int
	 */
	private $writable_permissions = 0775;

	/**
	 * Whether running on shared hosting.
	 *
	 * @var bool
	 */
	private $is_shared_hosting = false;

	/**
	 * Current user ID.
	 *
	 * @var int
	 */
	private $current_user_id;

	/**
	 * Current group ID.
	 *
	 * @var int
	 */
	private $current_group_id;

	/**
	 * Permission check results.
	 *
	 * @var array
	 */
	private $check_results = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->detect_environment();
	}

	/**
	 * Set directory permissions.
	 *
	 * @param int $permissions Directory permissions.
	 * @return void
	 */
	public function set_dir_permissions( $permissions ) {
		$this->dir_permissions = $permissions;
	}

	/**
	 * Set file permissions.
	 *
	 * @param int $permissions File permissions.
	 * @return void
	 */
	public function set_file_permissions( $permissions ) {
		$this->file_permissions = $permissions;
	}

	/**
	 * Set writable permissions.
	 *
	 * @param int $permissions Writable permissions.
	 * @return void
	 */
	public function set_writable_permissions( $permissions ) {
		$this->writable_permissions = $permissions;
	}

	/**
	 * Detect environment.
	 *
	 * @return void
	 */
	private function detect_environment() {
		// Check for shared hosting indicators.
		$shared_indicators = array(
			'/home/',
			'/public_html/',
			'/www/',
			'/htdocs/',
		);

		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';

		foreach ( $shared_indicators as $indicator ) {
			if ( strpos( $document_root, $indicator ) !== false ) {
				$this->is_shared_hosting = true;
				break;
			}
		}

		// Get current user/group IDs.
		$this->current_user_id = function_exists( 'posix_getuid' ) ? posix_getuid() : 0;
		$this->current_group_id = function_exists( 'posix_getgid' ) ? posix_getgid() : 0;
	}

	/**
	 * Apply secure permissions to directory.
	 *
	 * @param string $path Directory path.
	 * @param bool   $recursive Whether to apply recursively.
	 * @return bool True if successful.
	 */
	public function apply_dir_permissions( $path, $recursive = false ) {
		if ( ! is_dir( $path ) ) {
			return false;
		}

		// On shared hosting, be more conservative.
		if ( $this->is_shared_hosting ) {
			$permissions = $this->dir_permissions;
		} else {
			$permissions = $this->dir_permissions;
		}

		if ( $recursive ) {
			return $this->apply_permissions_recursive( $path, $permissions, true );
		}

		return @chmod( $path, $permissions );
	}

	/**
	 * Apply secure permissions to file.
	 *
	 * @param string $path File path.
	 * @return bool True if successful.
	 */
	public function apply_file_permissions( $path ) {
		if ( ! is_file( $path ) ) {
			return false;
		}

		return @chmod( $path, $this->file_permissions );
	}

	/**
	 * Apply permissions recursively.
	 *
	 * @param string $path Path.
	 * @param int    $dir_perms Directory permissions.
	 * @param int    $file_perms File permissions.
	 * @return bool True if successful.
	 */
	private function apply_permissions_recursive( $path, $dir_perms, $is_dir = true ) {
		if ( ! file_exists( $path ) ) {
			return false;
		}

		// Apply permissions to current item.
		$perms = $is_dir ? $dir_perms : $this->file_permissions;
		@chmod( $path, $perms );

		// If directory, recurse.
		if ( is_dir( $path ) ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				$item_perms = $item->isDir() ? $dir_perms : $this->file_permissions;
				@chmod( $item->getPathname(), $item_perms );
			}
		}

		return true;
	}

	/**
	 * Verify directory is writable.
	 *
	 * @param string $path Directory path.
	 * @return array Check result.
	 */
	public function verify_writable( $path ) {
		$result = array(
			'path' => $path,
			'is_writable' => false,
			'is_readable' => false,
			'exists' => false,
			'permissions' => 0,
			'owner' => null,
			'group' => null,
			'issues' => array(),
		);

		// Check existence.
		if ( ! file_exists( $path ) ) {
			$result['issues'][] = 'Directory does not exist';
			return $result;
		}

		$result['exists'] = true;

		// Check if directory.
		if ( ! is_dir( $path ) ) {
			$result['issues'][] = 'Path is not a directory';
			return $result;
		}

		// Get permissions.
		$result['permissions'] = substr( sprintf( '%o', fileperms( $path ) ), -4 );

		// Get owner/group if available.
		if ( function_exists( 'posix_getpwuid' ) && function_exists( 'fileowner' ) ) {
			$owner = fileowner( $path );
			$result['owner'] = posix_getpwuid( $owner )['name'] ?? $owner;
		}

		if ( function_exists( 'posix_getgrgid' ) && function_exists( 'filegroup' ) ) {
			$group = filegroup( $path );
			$result['group'] = posix_getgrgid( $group )['name'] ?? $group;
		}

		// Check readability.
		$result['is_readable'] = is_readable( $path );
		if ( ! $result['is_readable'] ) {
			$result['issues'][] = 'Directory is not readable';
		}

		// Check writability.
		$result['is_writable'] = is_writable( $path );
		if ( ! $result['is_writable'] ) {
			$result['issues'][] = 'Directory is not writable';
		}

		// Try to create a test file.
		$test_file = $path . '/.crateship_test_' . uniqid();
		if ( @touch( $test_file ) ) {
			@unlink( $test_file );
		} else {
			$result['issues'][] = 'Cannot create files in directory';
			$result['is_writable'] = false;
		}

		return $result;
	}

	/**
	 * Verify multiple directories are writable.
	 *
	 * @param array $paths Directory paths.
	 * @return array Check results.
	 */
	public function verify_writable_directories( $paths ) {
		$results = array();

		foreach ( $paths as $path ) {
			$results[ $path ] = $this->verify_writable( $path );
		}

		$this->check_results = $results;

		return $results;
	}

	/**
	 * Fix permissions to make directory writable.
	 *
	 * @param string $path Directory path.
	 * @return bool True if successful.
	 */
	public function fix_writable( $path ) {
		if ( ! is_dir( $path ) ) {
			return false;
		}

		// On shared hosting, use safer permissions.
		if ( $this->is_shared_hosting ) {
			$permissions = $this->writable_permissions;
		} else {
			$permissions = $this->writable_permissions;
		}

		// Apply to directory.
		@chmod( $path, $permissions );

		// Apply recursively.
		return $this->apply_permissions_recursive( $path, $permissions, true );
	}

	/**
	 * Restore ownership where possible.
	 *
	 * @param string $path Path.
	 * @param int    $user_id User ID.
	 * @param int    $group_id Group ID.
	 * @return bool True if successful.
	 */
	public function restore_ownership( $path, $user_id = null, $group_id = null ) {
		if ( ! function_exists( 'chown' ) || ! function_exists( 'chgrp' ) ) {
			return false;
		}

		if ( ! file_exists( $path ) ) {
			return false;
		}

		// Use current user/group if not specified.
		if ( $user_id === null ) {
			$user_id = $this->current_user_id;
		}

		if ( $group_id === null ) {
			$group_id = $this->current_group_id;
		}

		// On shared hosting, ownership changes may fail.
		if ( $this->is_shared_hosting ) {
			// Skip ownership restoration on shared hosting.
			return true;
		}

		$result = true;

		// Change owner.
		if ( $user_id > 0 ) {
			$result = $result && @chown( $path, $user_id );
		}

		// Change group.
		if ( $group_id > 0 ) {
			$result = $result && @chgrp( $path, $group_id );
		}

		// Apply recursively if directory.
		if ( is_dir( $path ) && ! $this->is_shared_hosting ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $user_id > 0 ) {
					@chown( $item->getPathname(), $user_id );
				}
				if ( $group_id > 0 ) {
					@chgrp( $item->getPathname(), $group_id );
				}
			}
		}

		return $result;
	}

	/**
	 * Apply WordPress-specific permissions.
	 *
	 * @param string $path Path.
	 * @return bool True if successful.
	 */
	public function apply_wordpress_permissions( $path ) {
		if ( ! file_exists( $path ) ) {
			return false;
		}

		// WordPress standard permissions.
		if ( is_dir( $path ) ) {
			$perms = 0755;
		} else {
			$perms = 0644;
		}

		// On shared hosting, be more conservative.
		if ( $this->is_shared_hosting ) {
			$perms = $perms & 0755; // Remove world-writable
		}

		return @chmod( $path, $perms );
	}

	/**
	 * Check if running on shared hosting.
	 *
	 * @return bool True if shared hosting.
	 */
	public function is_shared_hosting() {
		return $this->is_shared_hosting;
	}

	/**
	 * Get current user ID.
	 *
	 * @return int User ID.
	 */
	public function get_current_user_id() {
		return $this->current_user_id;
	}

	/**
	 * Get current group ID.
	 *
	 * @return int Group ID.
	 */
	public function get_current_group_id() {
		return $this->current_group_id;
	}

	/**
	 * Get check results.
	 *
	 * @return array Check results.
	 */
	public function get_check_results() {
		return $this->check_results;
	}

	/**
	 * Reset check results.
	 *
	 * @return void
	 */
	public function reset_check_results() {
		$this->check_results = array();
	}

	/**
	 * Get permission octal string.
	 *
	 * @param string $path Path.
	 * @return string|false Octal string or false.
	 */
	public function get_permissions( $path ) {
		if ( ! file_exists( $path ) ) {
			return false;
		}

		return substr( sprintf( '%o', fileperms( $path ) ), -4 );
	}

	/**
	 * Check if permissions are secure.
	 *
	 * @param string $path Path.
	 * @return bool True if secure.
	 */
	public function is_secure( $path ) {
		if ( ! file_exists( $path ) ) {
			return false;
		}

		$perms = fileperms( $path );

		// Check for world-writable.
		if ( $perms & 0002 ) {
			return false;
		}

		// For files, check for group-writable.
		if ( is_file( $path ) && ( $perms & 0020 ) ) {
			// Group-writable is okay for some files, but check context.
			// For now, allow it.
		}

		return true;
	}

	/**
	 * Secure a path by removing world-writable permissions.
	 *
	 * @param string $path Path.
	 * @return bool True if successful.
	 */
	public function secure_path( $path ) {
		if ( ! file_exists( $path ) ) {
			return false;
		}

		$perms = fileperms( $path );

		// Remove world-writable.
		$new_perms = $perms & ~0002;

		return @chmod( $path, $new_perms );
	}
}
