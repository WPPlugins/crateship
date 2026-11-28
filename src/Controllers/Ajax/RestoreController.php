<?php

namespace Crateship\Controllers\Ajax;

use Crateship\Core\Plugin;
use Crateship\Services\Restore\RestoreCoordinator;
use Crateship\Services\Import\ImportManager;
use Crateship\Controllers\Ajax\UploadManager;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RestoreController {

    /**
     * Plugin instance.
     *
     * @var Plugin
     */
    private $plugin;

    public function __construct( Plugin $plugin ) {
        $this->plugin = $plugin;
    }

    public function init() {
        add_action(
            'wp_ajax_crateship_restore',
            array( $this, 'handle_restore' )
        );
    }

    public function handle_restore() {
        
        check_ajax_referer(
            'crateship_upload',
            'nonce'
        );

        if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
            wp_send_json_error(
                array(
                    'message' => 'Permission denied.',
                )
            );
        }

        $upload_id = isset( $_POST['upload_id'] )
            ? crateship_clean_id( sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) )
            : '';

        if ( empty( $upload_id ) ) {
            wp_send_json_error(
                array(
                    'message' => 'Upload ID missing.',
                )
            );
        }

        $upload_manager = new UploadManager( $this->plugin );

        $metadata = $upload_manager->get_upload_metadata( $upload_id );

        if ( ! $metadata ) {
            wp_send_json_error(
                array(
                    'message' => 'Upload session not found.',
                )
            );
        }

        if (
            empty( $metadata['file_path'] ) ||
            ! file_exists( $metadata['file_path'] )
        ) {
            wp_send_json_error(
                array(
                    'message' => 'Uploaded backup file not found.',
                )
            );
        }

    try {

        $backup_file = $metadata['file_path'];

        $import = new ImportManager();

        $import->set_config(
            array(
                'temp_dir'              => CRATESHIP_DATA_DIR . 'temp',
                'extraction_dir'        => CRATESHIP_DATA_DIR . 'temp/extracted',
                'preserve_permissions'  => true,
                'overwrite'             => false,
                'exclude_patterns'      => array(),
            )
        );

        // Set progress callback for import.
        $import->set_progress_callback( array( $this, 'handle_import_progress' ) );

        $import_result = $import->import( $backup_file );
        
        crateship_debug_log( '[Crateship] handle_restore - import_result: ' . json_encode( $import_result ) );

        // Detect SQL file in extraction directory.
        $database_sql_file = $this->detect_database_sql_file( $import_result['extraction_dir'] );
        
        crateship_debug_log( '[Crateship] handle_restore - database_sql_file: ' . ( $database_sql_file ? $database_sql_file : 'NOT FOUND' ) );

        $restore = new RestoreCoordinator();

        $restore_config = array(
            'archive_path'            => $import_result['archive_path'],
            'source_dir'              => $import_result['extraction_dir'],
            'verify_integrity'        => false,
            'validate_before_restore' => false,
            'cleanup_after_restore'   => true,
            'resume'                  => false,
            // Files: overwrite anything already at the destination by
            // default. For a migration tool, the whole point is to replace
            // the site's content wholesale — leaving stale files from a
            // previous partial/failed import untouched silently produces a
            // mismatched site. User can choose 'skip' or 'rename' instead
            // via the "Conflict Resolution" dropdown in the import form.
            'conflict_strategy'       => $this->get_conflict_strategy(),
        );

        // Add database restore configuration if SQL file found.
        if ( $database_sql_file ) {
            $restore_config['restore_database'] = true;
            $restore_config['database_sql_file'] = $database_sql_file;

            // URL search-replace: rewrite the old site's URL to this site's
            // URL throughout the imported database (including inside
            // serialized data). Without this, an import from a different
            // domain leaves siteurl/home and all post/menu/widget content
            // pointing at the OLD domain, which typically makes the new
            // site appear to have no content (broken canonical redirects,
            // wrong asset URLs, front-page misconfiguration, etc.).
            $perform_search_replace = ! empty( $_POST['perform_search_replace'] );

            if ( $perform_search_replace ) {
                $new_url = isset( $_POST['new_site_url'] )
                    ? esc_url_raw( wp_unslash( $_POST['new_site_url'] ) )
                    : '';
                $old_url = isset( $_POST['old_site_url'] )
                    ? esc_url_raw( wp_unslash( $_POST['old_site_url'] ) )
                    : '';

                if ( empty( $new_url ) ) {
                    $new_url = home_url();
                }

                if ( empty( $old_url ) ) {
                    $old_url = $this->detect_old_site_url( $database_sql_file );
                }

                if ( ! empty( $old_url ) && ! empty( $new_url ) && rtrim( $old_url, '/' ) !== rtrim( $new_url, '/' ) ) {
                    $restore_config['perform_search_replace'] = true;
                    $restore_config['old_url']                = $old_url;
                    $restore_config['new_url']                = $new_url;
                } else {
                    crateship_debug_log( '[Crateship] Skipping URL search-replace: could not determine a distinct old site URL. old_url=' . $old_url . ' new_url=' . $new_url );
                }
            }
        } else {
            $restore_config['restore_database'] = false;
        }

        $restore->set_config( $restore_config );

        // Set progress callback for restore.
        $restore->set_progress_callback( array( $this, 'handle_restore_progress' ) );

        // Capture existing local activity history before a database
        // restore, since that step replaces the entire wp_options table
        // (including this plugin's own tracking data) with the source
        // site's data. See the restore_entries() call below.
        $pre_restore_activity = ! empty( $restore_config['restore_database'] )
            ? \Crateship\Services\Logging\ActivityLog::get_all()
            : array();


        $restore_result = $restore->restore();

        // The database restore above just replaced the entire wp_options
        // table with the source site's own data (as one of the restored
        // tables), which has no knowledge of this destination site's local
        // migration history — wiping out our own activity log as a side
        // effect. Restore it before recording this run, so history
        // survives across imports instead of being reset by every one.
        if ( ! empty( $restore_config['restore_database'] ) && ! empty( $pre_restore_activity ) ) {
            $current_activity = \Crateship\Services\Logging\ActivityLog::get_all();
            if ( empty( $current_activity ) ) {
                \Crateship\Services\Logging\ActivityLog::restore_entries( $pre_restore_activity );
            }
        }

        // Record this run in the dashboard's recent activity list.
        $import_summary_parts = array();
        if ( ! empty( $restore_config['restore_database'] ) ) {
            $import_summary_parts[] = __( 'Database restored', 'crateship' );
        }
        if ( ! empty( $restore_result['statistics']['files_restored'] ) ) {
            $import_summary_parts[] = sprintf(
                /* translators: %s: number of files restored. */
                __( '%s files', 'crateship' ),
                number_format_i18n( $restore_result['statistics']['files_restored'] )
            );
        }

        \Crateship\Services\Logging\ActivityLog::record_success(
            'import',
            ! empty( $import_summary_parts ) ? implode( ', ', $import_summary_parts ) : __( 'Import completed', 'crateship' ),
            array( 'upload_id' => $upload_id )
        );

        wp_send_json_success(
            array(
                'import'  => $import_result,
                'restore' => $restore_result,
            )
        );

    } catch ( \Exception $e ) {

        \Crateship\Services\Logging\ActivityLog::record_failure(
            'import',
            $e->getMessage(),
            array( 'upload_id' => isset( $upload_id ) ? $upload_id : '' )
        );

        wp_send_json_error(
            array(
                'message' => $e->getMessage(),
            )
        );

    }
    }

    /**
     * Read and validate the requested file-conflict strategy from the
     * import form. 'ask' is intentionally not offered as an option here —
     * this is a one-shot AJAX restore with no per-conflict interactive
     * prompt, so an 'ask' strategy would just leave every conflict
     * unresolved (RestoreConflictResolver only auto-resolves when the
     * strategy is not 'ask'), silently reproducing the original stale-file
     * bug. Default to 'overwrite', which matches what a migration is for.
     *
     * @return string One of 'overwrite', 'skip', 'rename'.
     */
    private function get_conflict_strategy() {
        $valid = array( 'overwrite', 'skip', 'rename' );
        $requested = isset( $_POST['conflict_strategy'] ) ? sanitize_text_field( wp_unslash( $_POST['conflict_strategy'] ) ) : 'overwrite'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is verified in handle_restore() before this helper runs.

        return in_array( $requested, $valid, true ) ? $requested : 'overwrite';
    }

    /**
     * Best-effort detection of the exported site's original URL by scanning
     * the SQL dump for the `siteurl` (or `home`) row in wp_options.
     *
     * @param string $sql_file Path to the extracted database.sql file.
     * @return string Detected URL, or empty string if not found.
     */
    private function detect_old_site_url( $sql_file ) {
        if ( ! is_readable( $sql_file ) ) {
            return '';
        }

        // The dump is typically small enough near the top (wp_options is
        // usually one of the first tables), but cap how much we scan so a
        // huge dump can't stall the request.
        $handle = fopen( $sql_file, 'rb' );
        if ( ! $handle ) {
            return '';
        }

        $buffer     = '';
        $max_bytes  = 5 * 1024 * 1024; // 5MB is generous for reaching wp_options rows.
        $read_bytes = 0;

        while ( ! feof( $handle ) && $read_bytes < $max_bytes ) {
            $buffer     .= fread( $handle, 65536 );
            $read_bytes += 65536;

            // 'siteurl' takes priority; fall back to 'home' if not found.
            if ( preg_match( "/'siteurl'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'/", $buffer, $matches )
                || preg_match( "/'home'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'/", $buffer, $matches ) ) {
                fclose( $handle );
                return stripslashes( $matches[1] );
            }
        }

        fclose( $handle );
        return '';
    }

    /**
     * Detect database SQL file in extraction directory.
     *
     * @param string $extraction_dir Extraction directory path.
     * @return string|false SQL file path or false if not found.
     */
    private function detect_database_sql_file( $extraction_dir ) {
        crateship_debug_log( '[Crateship] detect_database_sql_file - extraction_dir: ' . $extraction_dir );
        
        if ( ! is_dir( $extraction_dir ) ) {
            crateship_debug_log( '[Crateship] detect_database_sql_file - extraction_dir does not exist' );
            return false;
        }

        // Look for database.sql or similar files.
        $possible_files = array(
            'database.sql',
            'dump.sql',
            'backup.sql',
            'wordpress.sql',
        );

        foreach ( $possible_files as $file ) {
            $file_path = $extraction_dir . '/' . $file;
            crateship_debug_log( '[Crateship] detect_database_sql_file - checking: ' . $file_path . ' exists: ' . ( file_exists( $file_path ) ? 'yes' : 'no' ) );
            if ( file_exists( $file_path ) ) {
                crateship_debug_log( '[Crateship] detect_database_sql_file - FOUND: ' . $file_path );
                return $file_path;
            }
        }

        crateship_debug_log( '[Crateship] detect_database_sql_file - SQL file NOT found' );
        return false;
    }

    /**
     * Handle import progress events.
     *
     * @param string $event Event name.
     * @param array  $data Event data.
     * @param array  $stats Statistics.
     * @return void
     */
    public function handle_import_progress( $event, $data, $stats ) {
        // Store progress for potential frontend implementation.
        // For now, log to WordPress debug log.
        crateship_debug_log( sprintf( 'Import Progress: %s - %s', $event, json_encode( $data ) ) );
    }

    /**
     * Handle restore progress events.
     *
     * @param string $event Event name.
     * @param array  $data Event data.
     * @param array  $stats Statistics.
     * @return void
     */
    public function handle_restore_progress( $event, $data, $stats ) {
        // Store progress for potential frontend implementation.
        // For now, log to WordPress debug log.
        crateship_debug_log( sprintf( 'Restore Progress: %s - %s', $event, json_encode( $data ) ) );
    }
}