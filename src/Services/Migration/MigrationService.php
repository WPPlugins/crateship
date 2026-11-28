<?php
/**
 * Prefix- and URL-aware export/import orchestration.
 *
 * @package Crateship
 */

namespace Crateship\Services\Migration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Entry points:
 *  - export( $dir )                       writes manifest.json, returns prefixed table list
 *  - prepare_import( ... )                reads manifest, backs up destination DB, builds the prefix/URL context
 *  - finalize_import( $ctx )              usermeta/option key rewrite, serialization-safe URL replace, siteurl/home, cache flush
 *  - import( $sql, $dir, $opts )          standalone: prepare + restore + finalize
 */
class MigrationService {

	/**
	 * Export step: write manifest.json and list the tables that belong in database.sql.
	 *
	 * @param string $dir Export working directory (becomes the package root).
	 * @return array manifest, tables.
	 */
	public static function export( $dir ) {
		MigrationManifest::write( $dir );
		return array(
			'manifest' => MigrationManifest::build(),
			'tables'   => SafeDbDump::get_prefixed_tables(),
		);
	}

	/**
	 * Prepare an import.
	 *
	 * @param string $sql_file    Extracted database.sql.
	 * @param string $package_dir Directory holding manifest.json (extraction root).
	 * @param array  $opts        old_url, new_url, skip_backup.
	 * @return array Context for finalize_import() and DatabaseRestoreManager config.
	 * @throws \RuntimeException When the backup cannot be written.
	 */
	public static function prepare_import( $sql_file, $package_dir, array $opts = array() ) {
		global $wpdb;

		$manifest = MigrationManifest::read( $package_dir );
		self::log( $manifest ? 'manifest.json found (source prefix "' . $manifest['source_prefix'] . '")' : 'manifest.json missing - detecting source prefix from database.sql' );

		$source_prefix = $manifest ? (string) $manifest['source_prefix'] : PrefixRewriter::detect_prefix_from_sql( $sql_file );
		$dest_prefix   = $wpdb->prefix;

		$source_url  = $manifest && ! empty( $manifest['source_url'] ) ? $manifest['source_url'] : '';
		$source_home = $manifest && ! empty( $manifest['source_home'] ) ? $manifest['source_home'] : '';
		if ( '' === $source_home && ! empty( $opts['old_url'] ) ) {
			$source_home = $opts['old_url'];
		}
		if ( '' === $source_url ) {
			$source_url = $source_home;
		}
		$source_url  = untrailingslashit( $source_url );
		$source_home = untrailingslashit( $source_home );

		// Capture destination URLs BEFORE the options table is replaced.
		$dest_home = untrailingslashit( ! empty( $opts['new_url'] ) ? $opts['new_url'] : get_option( 'home' ) );
		if ( ! empty( $opts['new_url'] ) && $source_home && 0 === strpos( $source_url, $source_home ) ) {
			$dest_url = $dest_home . substr( $source_url, strlen( $source_home ) );
		} else {
			$dest_url = untrailingslashit( get_option( 'siteurl' ) );
		}

		$ctx = array(
			'source_prefix' => $source_prefix,
			'dest_prefix'   => $dest_prefix,
			'ignore_case'   => self::case_insensitive_tables(),
			'source_url'    => $source_url,
			'source_home'   => $source_home,
			'dest_url'      => $dest_url,
			'dest_home'     => $dest_home,
			'backup_file'   => '',
		);

		self::log( sprintf( 'prefix: "%s" -> "%s"; url: %s -> %s; home: %s -> %s', $source_prefix, $dest_prefix, $source_url, $dest_url, $source_home, $dest_home ) );

		if ( empty( $opts['skip_backup'] ) ) {
			$ctx['backup_file'] = self::backup_destination();
		}

		return $ctx;
	}

	/**
	 * Post-import fixes.
	 *
	 * @param array $ctx Context from prepare_import().
	 * @return array Stats.
	 */
	public static function finalize_import( array $ctx ) {
		global $wpdb;
		$stats = array();
		$from  = $ctx['source_prefix'];
		$to    = $ctx['dest_prefix'];

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		// 1. Prefixed keys.
		if ( $from !== $to && '' !== $from ) {
			$usermeta = $to . 'usermeta';
			$options  = $to . 'options';
			$cut      = strlen( $from ) + 1;

			$stats['usermeta_keys'] = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE IGNORE `{$usermeta}` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE BINARY LEFT(meta_key, %d) = %s",
					$to,
					$cut,
					strlen( $from ),
					$from
				)
			);
			self::log( 'usermeta.meta_key rewritten: ' . $stats['usermeta_keys'] );

			// Only options that are really prefixed: roles and multisite per-blog options.
			$stats['option_names'] = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE IGNORE `{$options}` SET option_name = CONCAT(%s, SUBSTRING(option_name, %d)) WHERE option_name = %s OR (BINARY LEFT(option_name, %d) = %s AND option_name REGEXP %s)",
					$to,
					$cut,
					$from . 'user_roles',
					strlen( $from ),
					$from,
					'^' . preg_quote( $from, '/' ) . '[0-9]+_'
				)
			);
			self::log( 'options.option_name rewritten: ' . $stats['option_names'] );
		}

		// 2. Serialization-safe URL replace (longest first so sub-paths win).
		$pairs = array();
		if ( $ctx['source_url'] && $ctx['dest_url'] ) {
			$pairs[ $ctx['source_url'] ] = $ctx['dest_url'];
		}
		if ( $ctx['source_home'] && $ctx['dest_home'] ) {
			$pairs[ $ctx['source_home'] ] = $ctx['dest_home'];
		}
		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$stats['search_replace'] = UrlSearchReplace::run_on_database( $pairs, $to, array( __CLASS__, 'log' ) );
		self::log( 'search-replace done via ' . $stats['search_replace']['method'] );

		// 3. siteurl / home.
		$opt_table = $to . 'options';
		$wpdb->query( $wpdb->prepare( "UPDATE `{$opt_table}` SET option_value = %s WHERE option_name = 'siteurl'", $ctx['dest_url'] ) );
		$wpdb->query( $wpdb->prepare( "UPDATE `{$opt_table}` SET option_value = %s WHERE option_name = 'home'", $ctx['dest_home'] ) );
		self::log( 'siteurl/home set to ' . $ctx['dest_url'] . ' / ' . $ctx['dest_home'] );

		// 4. Caches and rewrite rules.
		wp_cache_flush();
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$wpdb->query( "DELETE FROM `{$opt_table}` WHERE option_name = 'rewrite_rules'" );
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
		self::log( 'cache and rewrite rules flushed' );

		return $stats;
	}

	/**
	 * Standalone import: backup -> prefix-aware restore -> finalize.
	 *
	 * @param string $sql_file    database.sql.
	 * @param string $package_dir Extraction root (manifest.json, plugins/, themes/, uploads/).
	 * @param array  $opts        old_url, new_url, skip_backup.
	 * @return array
	 */
	public static function import( $sql_file, $package_dir, array $opts = array() ) {
		$ctx = self::prepare_import( $sql_file, $package_dir, $opts );

		$manager = new \Crateship\Services\Restore\DatabaseRestoreManager();
		$manager->set_config( array(
			'perform_search_replace' => false,
			'source_prefix'          => $ctx['source_prefix'],
			'dest_prefix'            => $ctx['dest_prefix'],
			'prefix_ignore_case'     => $ctx['ignore_case'],
		) );
		$restore = $manager->restore( $sql_file, array() );
		$final   = self::finalize_import( $ctx );

		return array( 'restore' => $restore, 'finalize' => $final, 'context' => $ctx );
	}

	/**
	 * Back up the destination's prefixed tables before any write.
	 *
	 * @return string Backup file path ('' when there is nothing to back up).
	 * @throws \RuntimeException On failure.
	 */
	public static function backup_destination() {
		$tables = SafeDbDump::get_prefixed_tables();
		if ( empty( $tables ) ) {
			return '';
		}
		$dir = CRATESHIP_DATA_DIR . 'backups';
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( 'Cannot create backup directory: ' . $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "Order allow,deny\nDeny from all\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		$file = $dir . '/pre-import-' . gmdate( 'Ymd-His' ) . '.sql';
		self::log( 'backing up ' . count( $tables ) . ' destination tables to ' . basename( $file ) );
		try {
			$r = SafeDbDump::dump( $file, $tables );
		} catch ( \Exception $e ) {
			throw new \RuntimeException( 'Destination database backup failed: ' . $e->getMessage() );
		}
		self::log( sprintf( 'backup complete: %d rows, %d bytes', $r['rows'], $r['bytes'] ) );

		// Keep the five newest pre-import backups.
		$old = glob( $dir . '/pre-import-*.sql' );
		if ( is_array( $old ) && count( $old ) > 5 ) {
			sort( $old );
			foreach ( array_slice( $old, 0, count( $old ) - 5 ) as $f ) {
				@unlink( $f );
			}
		}
		return $file;
	}

	/**
	 * Is the DB server's table-name comparison case-insensitive?
	 *
	 * @return bool
	 */
	public static function case_insensitive_tables() {
		global $wpdb;
		return 0 !== (int) $wpdb->get_var( 'SELECT @@lower_case_table_names' );
	}

	/**
	 * Log helper (public so it can be used as a callback).
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function log( $message ) {
		if ( function_exists( 'crateship_log_info' ) ) {
			crateship_log_info( '[Migration] ' . $message );
		} else {
			crateship_debug_log( '[Crateship] [Migration] ' . $message );
		}
	}
}
