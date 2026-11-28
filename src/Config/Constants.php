<?php
/**
 * Constants
 *
 * Defines plugin configuration constants.
 *
 * @package Crateship\Config
 */

namespace Crateship\Config;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chunk size constants.
 */
if ( ! defined( 'CRATESHIP_FILE_CHUNK_SIZE' ) ) {
	/**
	 * Number of files to copy per chunk.
	 *
	 * Can be overridden in wp-config.php:
	 * define( 'CRATESHIP_FILE_CHUNK_SIZE', 200 );
	 */
	define( 'CRATESHIP_FILE_CHUNK_SIZE', 100 );
}

if ( ! defined( 'CRATESHIP_ARCHIVE_CHUNK_SIZE' ) ) {
	/**
	 * Number of files to add to archive per chunk.
	 *
	 * Can be overridden in wp-config.php:
	 * define( 'CRATESHIP_ARCHIVE_CHUNK_SIZE', 50 );
	 */
	define( 'CRATESHIP_ARCHIVE_CHUNK_SIZE', 100 );
}

if ( ! defined( 'CRATESHIP_DB_ROW_CHUNK_SIZE' ) ) {
	/**
	 * Number of database rows to export per chunk.
	 *
	 * Can be overridden in wp-config.php:
	 * define( 'CRATESHIP_DB_ROW_CHUNK_SIZE', 5000 );
	 */
	define( 'CRATESHIP_DB_ROW_CHUNK_SIZE', 1000 );
}

if ( ! defined( 'CRATESHIP_LOCK_TIMEOUT' ) ) {
	/**
	 * Export lock timeout in seconds.
	 *
	 * Can be overridden in wp-config.php:
	 * define( 'CRATESHIP_LOCK_TIMEOUT', 600 );
	 */
	define( 'CRATESHIP_LOCK_TIMEOUT', 300 );
}

if ( ! defined( 'CRATESHIP_DEBUG_EXPORT' ) ) {
	/**
	 * Enable export diagnostic logging.
	 *
	 * When enabled, logs detailed export information including:
	 * - session_id
	 * - current phase
	 * - chunk number
	 * - processed files/rows
	 * - execution time
	 * - memory usage
	 *
	 * Can be overridden in wp-config.php:
	 * define( 'CRATESHIP_DEBUG_EXPORT', true );
	 */
	define( 'CRATESHIP_DEBUG_EXPORT', false );
}
