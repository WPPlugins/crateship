<?php
/**
 * RestoreConflictResolver
 *
 * Detects and resolves file conflicts during restore.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RestoreConflictResolver Class
 */
class RestoreConflictResolver {

	/**
	 * Source directory (extracted files).
	 *
	 * @var string
	 */
	private $source_dir;

	/**
	 * Destination directory.
	 *
	 * @var string
	 */
	private $dest_dir;

	/**
	 * Conflict resolution strategy.
	 *
	 * @var string
	 */
	private $strategy = 'ask'; // ask, overwrite, skip, rename

	/**
	 * Conflict decisions.
	 *
	 * @var array
	 */
	private $decisions = array();

	/**
	 * Detected conflicts.
	 *
	 * @var array
	 */
	private $conflicts = array();

	/**
	 * Conflict report.
	 *
	 * @var array
	 */
	private $report = array();

	/**
	 * Constructor.
	 *
	 * @param string $source_dir Source directory path.
	 * @param string $dest_dir Destination directory path.
	 */
	public function __construct( $source_dir = '', $dest_dir = '' ) {
		$this->source_dir = $source_dir;
		$this->dest_dir = $dest_dir;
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
	 * @param string $dir Destination directory path.
	 * @return void
	 */
	public function set_dest_dir( $dir ) {
		$this->dest_dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Set conflict resolution strategy.
	 *
	 * @param string $strategy Strategy (ask, overwrite, skip, rename).
	 * @return void
	 */
	public function set_strategy( $strategy ) {
		$valid_strategies = array( 'ask', 'overwrite', 'skip', 'rename' );
		if ( in_array( $strategy, $valid_strategies, true ) ) {
			$this->strategy = $strategy;
		}
	}

	/**
	 * Set conflict decision for specific file.
	 *
	 * @param string $file_path File path.
	 * @param string $decision Decision (overwrite, skip, rename).
	 * @return void
	 */
	public function set_decision( $file_path, $decision ) {
		$this->decisions[ $file_path ] = $decision;
	}

	/**
	 * Detect conflicts.
	 *
	 * @return array Detected conflicts.
	 */
	public function detect_conflicts() {
		$this->conflicts = array();
		$this->report = array(
			'total_files' => 0,
			'existing_files' => 0,
			'modified_files' => 0,
			'permission_conflicts' => 0,
			'conflicts_by_type' => array(),
			'files_to_overwrite' => 0,
			'files_to_skip' => 0,
			'files_to_rename' => 0,
			'unresolved_conflicts' => 0,
		);

		if ( ! is_dir( $this->source_dir ) ) {
			return $this->conflicts;
		}

		// Scan source files.
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->source_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$relative_path = substr( $item->getPathname(), strlen( $this->source_dir ) + 1 );
			$dest_file = $this->map_destination( $relative_path );

			$this->report['total_files']++;

			// Check if destination file exists.
			if ( file_exists( $dest_file ) ) {
				$this->detect_existing_file_conflict( $relative_path, $item, $dest_file );
			}

			// Check for permission conflicts.
			$this->detect_permission_conflict( $relative_path, $item, $dest_file );
		}

		// Calculate summary.
		$this->calculate_summary();

		return $this->conflicts;
	}

	/**
	 * Detect existing file conflict.
	 *
	 * @param string $relative_path Relative path.
	 * @param object $source_item Source file info.
	 * @param string $dest_file Destination file path.
	 * @return void
	 */
	private function detect_existing_file_conflict( $relative_path, $source_item, $dest_file ) {
		$conflict = array(
			'type' => 'existing_file',
			'file_path' => $relative_path,
			'source_size' => $source_item->isFile() ? $source_item->getSize() : 0,
			'source_mtime' => $source_item->getMTime(),
			'dest_size' => filesize( $dest_file ),
			'dest_mtime' => filemtime( $dest_file ),
			'is_modified' => false,
			'decision' => null,
		);

		// Check if file is modified.
		if ( $this->is_file_modified( $source_item->getPathname(), $dest_file ) ) {
			$conflict['is_modified'] = true;
			$conflict['type'] = 'modified_file';
			$this->report['modified_files']++;
		} else {
			$this->report['existing_files']++;
		}

		// Determine decision.
		$decision = $this->get_decision_for_file( $relative_path );
		$conflict['decision'] = $decision;

		// Track by type.
		$type_key = $conflict['type'];
		if ( ! isset( $this->report['conflicts_by_type'][ $type_key ] ) ) {
			$this->report['conflicts_by_type'][ $type_key ] = 0;
		}
		$this->report['conflicts_by_type'][ $type_key ]++;

		$this->conflicts[ $relative_path ] = $conflict;
	}

	/**
	 * Detect permission conflict.
	 *
	 * @param string $relative_path Relative path.
	 * @param object $source_item Source file info.
	 * @param string $dest_file Destination file path.
	 * @return void
	 */
	private function detect_permission_conflict( $relative_path, $source_item, $dest_file ) {
		if ( ! file_exists( $dest_file ) ) {
			return;
		}

		$source_mode = $source_item->getPerms();
		$dest_mode = fileperms( $dest_file );

		// Check if permissions differ.
		if ( $source_mode !== $dest_mode ) {
			$conflict = array(
				'type' => 'permission_conflict',
				'file_path' => $relative_path,
				'source_mode' => $source_mode,
				'dest_mode' => $dest_mode,
				'source_octal' => sprintf( '%o', $source_mode ),
				'dest_octal' => sprintf( '%o', $dest_mode ),
				'decision' => null,
			);

			// Determine decision.
			$decision = $this->get_decision_for_file( $relative_path );
			$conflict['decision'] = $decision;

			// Track.
			$this->report['permission_conflicts']++;
			$type_key = 'permission_conflict';
			if ( ! isset( $this->report['conflicts_by_type'][ $type_key ] ) ) {
				$this->report['conflicts_by_type'][ $type_key ] = 0;
			}
			$this->report['conflicts_by_type'][ $type_key ]++;

			// Add to conflicts if not already present.
			if ( ! isset( $this->conflicts[ $relative_path ] ) ) {
				$this->conflicts[ $relative_path ] = $conflict;
			} else {
				// Merge with existing conflict.
				$this->conflicts[ $relative_path ]['permission_conflict'] = $conflict;
			}
		}
	}

	/**
	 * Check if file is modified.
	 *
	 * @param string $source_file Source file path.
	 * @param string $dest_file Destination file path.
	 * @return bool True if modified.
	 */
	private function is_file_modified( $source_file, $dest_file ) {
		// Check size.
		if ( filesize( $source_file ) !== filesize( $dest_file ) ) {
			return true;
		}

		// Check modification time.
		if ( filemtime( $source_file ) !== filemtime( $dest_file ) ) {
			return true;
		}

		// Check MD5.
		return md5_file( $source_file ) !== md5_file( $dest_file );
	}

	/**
	 * Get decision for file.
	 *
	 * @param string $file_path File path.
	 * @return string Decision.
	 */
	private function get_decision_for_file( $file_path ) {
		// Check for explicit decision.
		if ( isset( $this->decisions[ $file_path ] ) ) {
			return $this->decisions[ $file_path ];
		}

		// Use strategy.
		switch ( $this->strategy ) {
			case 'overwrite':
				return 'overwrite';
			case 'skip':
				return 'skip';
			case 'rename':
				return 'rename';
			case 'ask':
			default:
				return 'ask';
		}
	}

	/**
	 * Calculate summary.
	 *
	 * @return void
	 */
	private function calculate_summary() {
		foreach ( $this->conflicts as $conflict ) {
			$decision = isset( $conflict['decision'] ) ? $conflict['decision'] : null;

			switch ( $decision ) {
				case 'overwrite':
					$this->report['files_to_overwrite']++;
					break;
				case 'skip':
					$this->report['files_to_skip']++;
					break;
				case 'rename':
					$this->report['files_to_rename']++;
					break;
				case 'ask':
				default:
					$this->report['unresolved_conflicts']++;
					break;
			}
		}
	}

	/**
	 * Generate conflict report.
	 *
	 * @return array Conflict report.
	 */
	public function generate_report() {
		return array(
			'summary' => $this->report,
			'conflicts' => $this->conflicts,
			'strategy' => $this->strategy,
			'source_dir' => $this->source_dir,
			'dest_dir' => $this->dest_dir,
		);
	}

	/**
	 * Get conflicts.
	 *
	 * @return array Conflicts.
	 */
	public function get_conflicts() {
		return $this->conflicts;
	}

	/**
	 * Get conflicts by type.
	 *
	 * @param string $type Conflict type.
	 * @return array Conflicts of type.
	 */
	public function get_conflicts_by_type( $type ) {
		$result = array();

		foreach ( $this->conflicts as $path => $conflict ) {
			if ( $conflict['type'] === $type ) {
				$result[ $path ] = $conflict;
			}
		}

		return $result;
	}

	/**
	 * Get unresolved conflicts.
	 *
	 * @return array Unresolved conflicts.
	 */
	public function get_unresolved_conflicts() {
		$result = array();

		foreach ( $this->conflicts as $path => $conflict ) {
			$decision = isset( $conflict['decision'] ) ? $conflict['decision'] : null;
			if ( $decision === 'ask' || $decision === null ) {
				$result[ $path ] = $conflict;
			}
		}

		return $result;
	}

	/**
	 * Resolve all conflicts with strategy.
	 *
	 * @param string $strategy Strategy to apply.
	 * @return int Number of conflicts resolved.
	 */
	public function resolve_all( $strategy ) {
		$count = 0;

		foreach ( $this->conflicts as $path => $conflict ) {
			$decision = isset( $conflict['decision'] ) ? $conflict['decision'] : null;
			if ( $decision === 'ask' || $decision === null ) {
				$this->decisions[ $path ] = $strategy;
				$this->conflicts[ $path ]['decision'] = $strategy;
				$count++;
			}
		}

		// Recalculate summary.
		$this->calculate_summary();

		return $count;
	}

	/**
	 * Resolve conflict for specific file.
	 *
	 * @param string $file_path File path.
	 * @param string $decision Decision.
	 * @return bool True if resolved.
	 */
	public function resolve_conflict( $file_path, $decision ) {
		if ( isset( $this->conflicts[ $file_path ] ) ) {
			$this->decisions[ $file_path ] = $decision;
			$this->conflicts[ $file_path ]['decision'] = $decision;

			// Recalculate summary.
			$this->calculate_summary();

			return true;
		}

		return false;
	}

	/**
	 * Get decision for file.
	 *
	 * @param string $file_path File path.
	 * @return string|null Decision.
	 */
	public function get_decision( $file_path ) {
		if ( isset( $this->conflicts[ $file_path ] ) ) {
			return isset( $this->conflicts[ $file_path ]['decision'] ) ? $this->conflicts[ $file_path ]['decision'] : null;
		}

		return null;
	}

	/**
	 * Get strategy.
	 *
	 * @return string Strategy.
	 */
	public function get_strategy() {
		return $this->strategy;
	}

	/**
	 * Get report summary.
	 *
	 * @return array Summary.
	 */
	public function get_summary() {
		return $this->report;
	}

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	public function reset() {
		$this->conflicts = array();
		$this->decisions = array();
		$this->report = array();
	}

	/**
	 * Check if there are unresolved conflicts.
	 *
	 * @return bool True if unresolved.
	 */
	public function has_unresolved_conflicts() {
		return count( $this->get_unresolved_conflicts() ) > 0;
	}

	/**
	 * Get conflict count.
	 *
	 * @return int Conflict count.
	 */
	public function get_conflict_count() {
		return count( $this->conflicts );
	}

	/**
	 * Get unresolved conflict count.
	 *
	 * @return int Unresolved count.
	 */
	public function get_unresolved_count() {
		return count( $this->get_unresolved_conflicts() );
	}

	/**
	 * Map a package-relative path (uploads/..., themes/..., plugins/...) to its real location.
	 *
	 * @param string $relative_path Path relative to the package root.
	 * @return string Absolute destination path.
	 */
	private function map_destination( $relative_path ) {
		$relative_path = ltrim( str_replace( '\\', '/', $relative_path ), '/' );
		$parts         = explode( '/', $relative_path, 2 );
		$roots         = crateship_content_roots();

		if ( isset( $roots[ $parts[0] ] ) && isset( $parts[1] ) ) {
			return $roots[ $parts[0] ] . '/' . $parts[1];
		}

		return $this->dest_dir . '/' . $relative_path;
	}
}
