<?php
/**
 * Safe, resumable-friendly database dump helper.
 *
 * @package Crateship
 */

namespace Crateship\Services\Migration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dumps tables that match a prefix (default: $wpdb->prefix) to a .sql file
 * using paged SELECTs and real escaping, so it is safe on large tables and
 * on binary / multi-line data.
 */
class SafeDbDump {

	/**
	 * Tables whose names start with the given prefix (LIKE-escaped, exact prefix match).
	 *
	 * @param string|null $prefix Prefix (default current).
	 * @return string[]
	 */
	public static function get_prefixed_tables( $prefix = null ) {
		global $wpdb;
		$prefix = null === $prefix ? $wpdb->prefix : $prefix;
		$all    = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		// LIKE is case-insensitive on many servers and "_" is escaped; enforce an exact prefix.
		return array_values(
			array_filter(
				(array) $all,
				function ( $t ) use ( $prefix ) {
					return 0 === strpos( $t, $prefix );
				}
			)
		);
	}

	/**
	 * Dump tables to a file.
	 *
	 * @param string        $file   Output file.
	 * @param string[]|null $tables Tables (default: all prefixed tables).
	 * @param int           $batch  Rows per SELECT.
	 * @return array tables, rows, bytes.
	 * @throws \RuntimeException On failure.
	 */
	public static function dump( $file, $tables = null, $batch = 500 ) {
		global $wpdb;
		$tables = null === $tables ? self::get_prefixed_tables() : $tables;
		$fh     = @fopen( $file, 'wb' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'Cannot write dump file: ' . $file );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		fwrite( $fh, "-- Crateship dump\n-- Generated: " . gmdate( 'c' ) . "\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n" );

		$rows_total = 0;
		foreach ( $tables as $table ) {
			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
			if ( empty( $create[1] ) ) {
				continue; // View or vanished table.
			}
			fwrite( $fh, "DROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n\n" );

			$cols    = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
			$numeric = array();
			$binary  = array();
			$names   = array();
			foreach ( $cols as $c ) {
				$names[]                 = '`' . $c['Field'] . '`';
				$numeric[ $c['Field'] ]  = (bool) preg_match( '/^(tiny|small|medium|big)?int|^decimal|^float|^double|^year/i', $c['Type'] );
				$binary[ $c['Field'] ]   = (bool) preg_match( '/blob|binary/i', $c['Type'] );
			}
			$col_list = implode( ',', $names );

			$offset = 0;
			do {
				$rows = $wpdb->get_results( "SELECT * FROM `{$table}` LIMIT {$batch} OFFSET {$offset}", ARRAY_A );
				if ( empty( $rows ) ) {
					break;
				}
				$values = array();
				foreach ( $rows as $row ) {
					$vals = array();
					foreach ( $row as $field => $v ) {
						if ( null === $v ) {
							$vals[] = 'NULL';
						} elseif ( $numeric[ $field ] && preg_match( '/^-?\d+(\.\d+)?$/', $v ) ) {
							$vals[] = $v;
						} elseif ( $binary[ $field ] && '' !== $v ) {
							$vals[] = '0x' . bin2hex( $v );
						} else {
							$vals[] = "'" . self::escape( $v ) . "'";
						}
					}
					$values[] = '(' . implode( ',', $vals ) . ')';
				}
				fwrite( $fh, "INSERT INTO `{$table}` ({$col_list}) VALUES\n" . implode( ",\n", $values ) . ";\n" );
				$rows_total += count( $rows );
				$offset     += $batch;
			} while ( count( $rows ) === $batch );

			fwrite( $fh, "\n" );
		}

		fwrite( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
		fclose( $fh );

		return array(
			'tables' => count( $tables ),
			'rows'   => $rows_total,
			'bytes'  => (int) filesize( $file ),
		);
	}

	/**
	 * Escape a string for a quoted SQL literal (via wpdb when possible).
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function escape( $v ) {
		global $wpdb;
		if ( isset( $wpdb ) && method_exists( $wpdb, '_real_escape' ) ) {
			return $wpdb->_real_escape( $v );
		}
		return addslashes( $v );
	}
}
