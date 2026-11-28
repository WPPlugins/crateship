<?php
/**
 * FileRestoreService
 *
 * Restores files from extracted archive.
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
 * FileRestoreService Class
 */
class FileRestoreService {

	/**
	 * Source directory (extracted files).
	 *
	 * @var string
	 */
	private $source_dir;

	/**
	 * Destination directories.
	 *
	 * @var array
	 */
	private $destinations = array();

	/**
	 * Chunk size for processing.
	 *
	 * @var int
	 */
	private $chunk_size = 100;

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Restore statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Resume state.
	 *
	 * @var array
	 */
	private $resume_state = array();

	/**
	 * Whether to preserve timestamps.
	 *
	 * @var bool
	 */
	private $preserve_timestamps = true;

	/**
	 * Whether to preserve permissions.
	 *
	 * @var bool
	 */
	private $preserve_permissions = true;

	/**
	 * Constructor.
	 *
	 * @param string $source_dir Source directory path.
	 */
	public function __construct( $source_dir = '' ) {
		$this->source_dir = $source_dir;

		// Set default destinations.
		$this->destinations = crateship_content_roots();
	}

	/**
	 * Set source directory.
	 *
	 * @param string $dir Source directory path.
	 * @return void
	 */
	public function set_source_dir( $dir ) {
		$this->source_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set destination directory.
	 *
	 * @param string $type Type (uploads, themes, plugins).
	 * @param string $path Destination path.
	 * @return void
	 */
	public function set_destination( $type, $path ) {
		$this->destinations[ $type ] = rtrim( $path, '/\\' );
	}

	/**
	 * Set chunk size.
	 *
	 * @param int $size Chunk size.
	 * @return void
	 */
	public function set_chunk_size( $size ) {
		$this->chunk_size = max( 1, intval( $size ) );
	}

	/**
	 * Set progress callback.
	 *
	 * @param callable $callback Progress callback function.
	 * @return void
	 */
	public function set_progress_callback( $callback ) {
		if ( is_callable( $callback ) ) {
			$this->progress_callback = $callback;
		}
	}

	/**
	 * Set preserve timestamps.
	 *
	 * @param bool $preserve Whether to preserve timestamps.
	 * @return void
	 */
	public function set_preserve_timestamps( $preserve ) {
		$this->preserve_timestamps = (bool) $preserve;
	}

	/**
	 * Set preserve permissions.
	 *
	 * @param bool $preserve Whether to preserve permissions.
	 * @return void
	 */
	public function set_preserve_permissions( $preserve ) {
		$this->preserve_permissions = (bool) $preserve;
	}

	/**
	 * Restore files.
	 *
	 * @param array $options Restore options.
	 * @return array Restore results.
	 * @throws RecoveryException If restore fails.
	 */
	public function restore( $options = array() ) {
		$defaults = array(
			'restore_uploads' => true,
			'restore_themes' => true,
			'restore_plugins' => true,
			'resume' => false,
			'resume_session_id' => '',
		);

		$options = wp_parse_args( $options, $defaults );

		// Initialize statistics.
		$this->stats = array(
			'total_files' => 0,
			'files_restored' => 0,
			'files_skipped' => 0,
			'files_failed' => 0,
			'total_size' => 0,
			'bytes_restored' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		// Load resume state if resuming.
		if ( $options['resume'] && ! empty( $options['resume_session_id'] ) ) {
			$this->load_resume_state( $options['resume_session_id'] );
		} else {
			$this->resume_state = array();
		}

		$this->trigger_progress( 'restore_start', array(
			'options' => $options,
			'resuming' => $options['resume'],
		) );

		try {
			// Restore uploads.
			if ( $options['restore_uploads'] ) {
				$this->restore_type( 'uploads' );
			}

			// Restore themes.
			if ( $options['restore_themes'] ) {
				$this->restore_type( 'themes' );
			}

			// Restore plugins.
			if ( $options['restore_plugins'] ) {
				$this->restore_type( 'plugins' );
			}

			// Finalize statistics.
			$this->stats['end_time'] = microtime( true );
			$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

			// Clear resume state on success.
			if ( $options['resume'] ) {
				$this->clear_resume_state( $options['resume_session_id'] );
			}

			$this->trigger_progress( 'restore_complete', array(
				'statistics' => $this->stats,
			) );

			return array(
				'success' => true,
				'statistics' => $this->stats,
			);

		} catch ( \Exception $e ) {
			// Save resume state on failure.
			if ( ! $options['resume'] ) {
				$session_id = $this->save_resume_state();
				$this->trigger_progress( 'restore_failed', array(
					'error' => $e->getMessage(),
					'resume_session_id' => $session_id,
					'statistics' => $this->stats,
				) );
			} else {
				$this->trigger_progress( 'restore_failed', array(
					'error' => $e->getMessage(),
					'statistics' => $this->stats,
				) );
			}

			throw new RecoveryException(
				sprintf( 'File restore failed: %s', $e->getMessage() ),
				4003,
				$e
			);
		}
	}

	/**
	 * Restore specific type.
	 *
	 * @param string $type Type (uploads, themes, plugins).
	 * @return void
	 * @throws RecoveryException If restore fails.
	 */
	private function restore_type( $type ) {
		$source_path = $this->source_dir . '/' . $type;
		$dest_path = $this->destinations[ $type ];

		if ( ! isset( $dest_path ) ) {
			throw new RecoveryException(
				sprintf( 'Destination not set for type: %s', $type ),
				4004
			);
		}

		if ( ! is_dir( $source_path ) ) {
			$this->trigger_progress( 'type_skipped', array(
				'type' => $type,
				'reason' => 'source directory not found',
			) );
			return;
		}

		// Create destination directory.
		if ( ! wp_mkdir_p( $dest_path ) ) {
			throw new RecoveryException(
				sprintf( 'Failed to create destination directory: %s', $dest_path ),
				4005
			);
		}

		$this->trigger_progress( 'type_start', array(
			'type' => $type,
			'source' => $source_path,
			'destination' => $dest_path,
		) );

		// Get all files to restore.
		$files = $this->get_files_to_restore( $source_path );
		$this->stats['total_files'] += count( $files );

		// Process in chunks.
		$chunks = array_chunk( $files, $this->chunk_size );
		$total_chunks = count( $chunks );

		foreach ( $chunks as $chunk_index => $chunk ) {
			// Check if this chunk was already processed.
			$chunk_key = "{$type}_chunk_{$chunk_index}";
			if ( isset( $this->resume_state[ $chunk_key ] ) ) {
				continue;
			}

			$this->trigger_progress( 'chunk_start', array(
				'type' => $type,
				'chunk_index' => $chunk_index,
				'total_chunks' => $total_chunks,
				'chunk_size' => count( $chunk ),
			) );

			// Process files in chunk.
			foreach ( $chunk as $file ) {
				$this->restore_file( $file, $source_path, $dest_path );
			}

			// Mark chunk as processed.
			$this->resume_state[ $chunk_key ] = true;

			$this->trigger_progress( 'chunk_complete', array(
				'type' => $type,
				'chunk_index' => $chunk_index,
				'total_chunks' => $total_chunks,
			) );
		}

		$this->trigger_progress( 'type_complete', array(
			'type' => $type,
		) );
	}

	/**
	 * Get files to restore.
	 *
	 * @param string $source_path Source path.
	 * @return array Files to restore.
	 */
	private function get_files_to_restore( $source_path ) {
		$files = array();

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source_path, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$relative_path = substr( $item->getPathname(), strlen( $source_path ) + 1 );
			$files[] = array(
				'path' => $item->getPathname(),
				'relative_path' => $relative_path,
				'is_dir' => $item->isDir(),
				'size' => $item->isFile() ? $item->getSize() : 0,
				'mtime' => $item->getMTime(),
				'mode' => $item->getPerms(),
			);
		}

		return $files;
	}

	/**
	 * Restore single file.
	 *
	 * @param array  $file File info.
	 * @param string $source_path Source path.
	 * @param string $dest_path Destination path.
	 * @return void
	 */
	private function restore_file( $file, $source_path, $dest_path ) {
		$dest_file = $dest_path . '/' . $file['relative_path'];

		// Never let a restore overwrite this plugin's own currently-running
		// files. An export package includes the migration plugin's own
		// folder if it was installed on the source site — restoring that
		// mid-request would silently replace the very code that's
		// currently executing this import, with whatever version happened
		// to be on the source site. The export side already excludes this
		// plugin's folder by default; this is a second, independent check
		// so an older archive (built before that default existed) can't
		// cause the same problem.
		$normalized_dest = wp_normalize_path( $dest_file );

		// Protected folders: this plugin and its Pro add-on (filterable).
		$protected_dirs = apply_filters(
			'crateship_protected_plugin_dirs',
			array( CRATESHIP_PLUGIN_DIR, trailingslashit( WP_PLUGIN_DIR ) . 'crateship-pro' )
		);
		foreach ( (array) $protected_dirs as $protected_dir ) {
			$protected_dir = rtrim( wp_normalize_path( $protected_dir ), '/' );
			if ( 0 === strpos( $normalized_dest, $protected_dir . '/' ) || $normalized_dest === $protected_dir ) {
				$this->stats['files_skipped']++;
				return;
			}
		}

		// Reject package paths that try to leave their folder, and source files that are
		// symlinks or sit outside the extracted package.
		$clean_rel = str_replace( '\\', '/', (string) $file['relative_path'] );
		if ( '' === $clean_rel || '/' === $clean_rel[0] || false !== strpos( $clean_rel, "\0" ) || in_array( '..', explode( '/', $clean_rel ), true ) ) {
			$this->stats['files_skipped']++;
			return;
		}
		if ( empty( $file['is_dir'] ) ) {
			$real_source = realpath( $file['path'] );
			$real_pkg    = realpath( $source_path );
			if ( is_link( $file['path'] ) || false === $real_source || false === $real_pkg ||
				0 !== strpos( wp_normalize_path( $real_source ), trailingslashit( wp_normalize_path( $real_pkg ) ) ) ) {
				$this->stats['files_skipped']++;
				return;
			}
		}

		// Never write through a symlink, and never write outside the destination root.
		if ( is_link( $dest_file ) ) {
			$this->stats['files_skipped']++;
			return;
		}
		$dest_parent = dirname( $dest_file );
		if ( ! is_dir( $dest_parent ) ) {
			wp_mkdir_p( $dest_parent );
		}
		$real_root   = realpath( $dest_path );
		$real_parent = realpath( $dest_parent );
		if ( false === $real_root || false === $real_parent ||
			( wp_normalize_path( $real_parent ) !== wp_normalize_path( $real_root ) &&
			0 !== strpos( trailingslashit( wp_normalize_path( $real_parent ) ), trailingslashit( wp_normalize_path( $real_root ) ) ) ) ) {
			$this->stats['files_skipped']++;
			return;
		}
		foreach ( (array) $protected_dirs as $protected_dir ) {
			$protected_real = realpath( $protected_dir );
			if ( false !== $protected_real && 0 === strpos( trailingslashit( wp_normalize_path( $real_parent ) ), trailingslashit( wp_normalize_path( $protected_real ) ) ) ) {
				$this->stats['files_skipped']++;
				return;
			}
		}

		// Create directory if needed.
		if ( $file['is_dir'] ) {
			if ( ! is_dir( $dest_file ) ) {
				wp_mkdir_p( $dest_file );
			}

			// Preserve permissions.
			if ( $this->preserve_permissions && isset( $file['mode'] ) ) {
				@chmod( $dest_file, $file['mode'] );
			}

			return;
		}

		// Check if file already exists and is identical.
		if ( file_exists( $dest_file ) ) {
			if ( $this->files_identical( $file['path'], $dest_file ) ) {
				$this->stats['files_skipped']++;
				return;
			}
		}

		// Copy file.
		$copy_result = copy( $file['path'], $dest_file );

		if ( $copy_result === false ) {
			$this->stats['files_failed']++;
			crateship_log_error( sprintf( 'Failed to copy file: %s to %s', $file['path'], $dest_file ) );
			return;
		}

		// Preserve timestamp.
		if ( $this->preserve_timestamps && isset( $file['mtime'] ) ) {
			@touch( $dest_file, $file['mtime'] );
		}

		// Preserve permissions.
		if ( $this->preserve_permissions && isset( $file['mode'] ) ) {
			@chmod( $dest_file, $file['mode'] );
		}

		$this->stats['files_restored']++;
		$this->stats['bytes_restored'] += $file['size'];

		$this->trigger_progress( 'file_restored', array(
			'file' => $file['relative_path'],
			'size' => $file['size'],
		) );
	}

	/**
	 * Check if files are identical.
	 *
	 * @param string $file1 First file path.
	 * @param string $file2 Second file path.
	 * @return bool True if identical.
	 */
	private function files_identical( $file1, $file2 ) {
		if ( ! file_exists( $file1 ) || ! file_exists( $file2 ) ) {
			return false;
		}

		if ( filesize( $file1 ) !== filesize( $file2 ) ) {
			return false;
		}

		return md5_file( $file1 ) === md5_file( $file2 );
	}

	/**
	 * Save resume state.
	 *
	 * @return string Session ID.
	 */
	private function save_resume_state() {
		$session_id = uniqid( 'file_restore_', true );
		$key = 'crateship_resume_' . $session_id;

		$state = array(
			'resume_state' => $this->resume_state,
			'statistics' => $this->stats,
			'source_dir' => $this->source_dir,
			'destinations' => $this->destinations,
			'timestamp' => time(),
		);

		set_transient( $key, $state, DAY_IN_SECONDS );

		return $session_id;
	}

	/**
	 * Load resume state.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	private function load_resume_state( $session_id ) {
		$key = 'crateship_resume_' . $session_id;
		$state = get_transient( $key );

		if ( $state !== false && is_array( $state ) ) {
			$this->resume_state = $state['resume_state'];
			$this->stats = $state['statistics'];
			$this->source_dir = $state['source_dir'];
			$this->destinations = $state['destinations'];
		}
	}

	/**
	 * Clear resume state.
	 *
	 * @param string $session_id Session ID.
	 * @return void
	 */
	private function clear_resume_state( $session_id ) {
		$key = 'crateship_resume_' . $session_id;
		delete_transient( $key );
	}

	/**
	 * Trigger progress callback.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @return void
	 */
	private function trigger_progress( $event, $data = array() ) {
		if ( is_callable( $this->progress_callback ) ) {
			call_user_func( $this->progress_callback, $event, $data, $this->stats );
		}
	}

	/**
	 * Get statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Get resume state.
	 *
	 * @return array Resume state.
	 */
	public function get_resume_state() {
		return $this->resume_state;
	}

	/**
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array();
	}

	/**
	 * Get source directory.
	 *
	 * @return string Source directory.
	 */
	public function get_source_dir() {
		return $this->source_dir;
	}

	/**
	 * Get destination.
	 *
	 * @param string $type Type.
	 * @return string Destination path.
	 */
	public function get_destination( $type ) {
		return isset( $this->destinations[ $type ] ) ? $this->destinations[ $type ] : '';
	}

	/**
	 * Get all destinations.
	 *
	 * @return array Destinations.
	 */
	public function get_destinations() {
		return $this->destinations;
	}
}
