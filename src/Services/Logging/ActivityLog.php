<?php
/**
 * ActivityLog
 *
 * Persists a short, browsable history of recent export/import runs so the
 * dashboard's "Recent Activity" panel has real data to show, instead of
 * always reporting "No recent activity." Stored as a single wp_options row
 * (capped at MAX_ENTRIES) — deliberately lightweight; the full run detail
 * still lives in the per-run log files under logs/, which this links to.
 *
 * @package Crateship\Services\Logging
 */

namespace Crateship\Services\Logging;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ActivityLog Class
 */
class ActivityLog {

	/**
	 * Option key the activity list is stored under.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'activity_log';

	/**
	 * Maximum number of entries to retain. Older entries are dropped.
	 *
	 * @var int
	 */
	const MAX_ENTRIES = 20;

	/**
	 * Record a completed or failed export/import run.
	 *
	 * @param string $type       'export' or 'import'.
	 * @param string $status     'completed' or 'failed'.
	 * @param string $details    Short human-readable summary (e.g. "12.4 MB, 340 files, 1,204 rows").
	 * @param array  $meta       Optional extra structured data (log file path, session id, etc.).
	 * @return void
	 */
	public static function record( $type, $status, $details = '', $meta = array() ) {
		$entries = self::get_all();

		$entry = array(
			'timestamp'    => time(),
			'date'         => current_time( 'mysql' ),
			'type'         => $type,
			'type_label'   => self::type_label( $type ),
			'status'       => $status,
			'status_label' => self::status_label( $status ),
			'details'      => $details,
			'meta'         => $meta,
		);

		array_unshift( $entries, $entry );

		self::save( $entries );
	}

	/**
	 * Directly write a given set of entries back to storage, bypassing the
	 * normal "add one new entry" flow. Used to restore this plugin's own
	 * activity history after a database restore, since that process
	 * replaces the entire wp_options table with the source site's data —
	 * which naturally has no knowledge of this destination site's local
	 * migration history — wiping it out as a side effect otherwise.
	 *
	 * @param array $entries Entries array, in the same shape get_all() returns.
	 * @return void
	 */
	public static function restore_entries( $entries ) {
		if ( ! is_array( $entries ) ) {
			return;
		}

		self::save( $entries );
	}

	/**
	 * Write entries via a direct SQL upsert, bypassing update_option().
	 *
	 * Explicitly sets autoload='no' rather than leaving it to WordPress's
	 * default handling. Modern WordPress (6.6+) can classify a newly
	 * created option's autoload as 'auto' and decide dynamically whether
	 * to include it in the bulk alloptions cache based on observed usage
	 * over time — which in practice showed up as a successful write not
	 * reliably visible to get_option() in the very next request, despite
	 * the row genuinely being present in the database throughout. This
	 * value doesn't need to be autoloaded (it's only read by our own
	 * dashboard code), so sidestep that behavior entirely rather than
	 * work around it.
	 *
	 * @param array $entries Entries to persist.
	 * @return void
	 */
	private static function save( $entries ) {
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, 0, self::MAX_ENTRIES );
		}

		global $wpdb;

		$option_name = 'crateship_' . self::OPTION_KEY;
		$serialized  = maybe_serialize( $entries );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
				VALUES (%s, %s, 'no')
				ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
				$option_name,
				$serialized
			)
		);
	}

	/**
	 * Convenience wrapper for a successful run.
	 *
	 * @param string $type    'export' or 'import'.
	 * @param string $details Short human-readable summary.
	 * @param array  $meta    Optional extra structured data.
	 * @return void
	 */
	public static function record_success( $type, $details = '', $meta = array() ) {
		self::record( $type, 'completed', $details, $meta );
	}

	/**
	 * Convenience wrapper for a failed run.
	 *
	 * @param string $type    'export' or 'import'.
	 * @param string $details Short human-readable summary (typically the error message).
	 * @param array  $meta    Optional extra structured data.
	 * @return void
	 */
	public static function record_failure( $type, $details = '', $meta = array() ) {
		self::record( $type, 'failed', $details, $meta );
	}

	/**
	 * Get all recorded entries, most recent first.
	 *
	 * Deliberately reads via a direct, uncached database query rather than
	 * get_option(). A newly-created option's caching behavior in modern
	 * WordPress (6.6+'s dynamic 'auto' autoload classification) can be
	 * inconsistent request-to-request until WordPress "settles" on how to
	 * treat it — observed in practice as a successful write not reliably
	 * visible to get_option() in the very next request, despite the row
	 * genuinely being present in the database throughout. Reading this
	 * small, admin-only value directly sidesteps that entirely.
	 *
	 * @return array
	 */
	public static function get_all() {
		global $wpdb;

		$option_name = 'crateship_' . self::OPTION_KEY;
		$raw = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option_name )
		);

		if ( null === $raw ) {
			return array();
		}

		$entries = maybe_unserialize( $raw );

		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Get the single most recent entry, or null if none recorded yet.
	 *
	 * @return array|null
	 */
	public static function get_latest() {
		$entries = self::get_all();
		return ! empty( $entries ) ? $entries[0] : null;
	}

	/**
	 * Human-readable label for a run type.
	 *
	 * @param string $type 'export' or 'import'.
	 * @return string
	 */
	private static function type_label( $type ) {
		switch ( $type ) {
			case 'export':
				return __( 'Export', 'crateship' );
			case 'import':
				return __( 'Import', 'crateship' );
			default:
				return ucfirst( $type );
		}
	}

	/**
	 * Human-readable label for a run status.
	 *
	 * @param string $status 'completed' or 'failed'.
	 * @return string
	 */
	private static function status_label( $status ) {
		switch ( $status ) {
			case 'completed':
				return __( 'Completed', 'crateship' );
			case 'failed':
				return __( 'Failed', 'crateship' );
			case 'in_progress':
				return __( 'In Progress', 'crateship' );
			default:
				return ucfirst( $status );
		}
	}
}
