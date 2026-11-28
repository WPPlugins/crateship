<?php
/**
 * Table-prefix rewrite helper.
 *
 * @package Crateship
 */

namespace Crateship\Services\Migration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites a source table prefix to a destination prefix inside SQL statements
 * and inside prefixed values (usermeta.meta_key, options.option_name).
 */
class PrefixRewriter {

	/**
	 * Statement heads whose table identifier(s) must be renamed.
	 * Only the identifier directly after the keyword is touched, so row data
	 * (which may legitimately contain the prefix text) is never modified.
	 */
	const HEAD_PATTERN = '/\b(CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|ALTER\s+TABLE|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|TRUNCATE(?:\s+TABLE)?|LOCK\s+TABLES|RENAME\s+TABLE|CREATE\s+(?:UNIQUE\s+|FULLTEXT\s+)?INDEX\s+`?[\w$]+`?\s+ON)\s+/i';

	/**
	 * Rewrite the prefix in one SQL statement.
	 *
	 * @param string $sql         SQL statement.
	 * @param string $from        Source prefix.
	 * @param string $to          Destination prefix.
	 * @param bool   $ignore_case Match prefix case-insensitively (case-insensitive file systems).
	 * @return string
	 */
	public static function rewrite_statement( $sql, $from, $to, $ignore_case = false ) {
		if ( '' === $from || $from === $to || '' === trim( $sql ) ) {
			return $sql;
		}

		$head_len = min( strlen( $sql ), 400 );
		$head     = substr( $sql, 0, $head_len );
		$rest     = substr( $sql, $head_len );

		// Only the leading keyword + identifier list lives in the head; do the rename there.
		if ( preg_match( self::HEAD_PATTERN, $head, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos    = $m[0][1] + strlen( $m[0][0] );
			$before = substr( $head, 0, $pos );
			$after  = substr( $head, $pos );

			if ( preg_match( '/^LOCK\s+TABLES/i', $m[1][0] ) ) {
				// LOCK TABLES `a` WRITE, `b` READ  - rename every identifier up to the end of statement.
				$full  = $after . $rest;
				$rest  = '';
				$after = preg_replace_callback(
					'/`([^`]+)`/',
					function ( $t ) use ( $from, $to, $ignore_case ) {
						return '`' . self::rewrite_table_name( $t[1], $from, $to, $ignore_case ) . '`';
					},
					$full
				);
			} else {
				$after = self::rewrite_first_identifier( $after, $from, $to, $ignore_case );
			}
			$head = $before . $after;
		}

		// Foreign keys in CREATE/ALTER bodies: REFERENCES `prefix_table`.
		if ( stripos( $sql, 'REFERENCES' ) !== false && preg_match( '/^\s*(CREATE|ALTER)\b/i', $head ) ) {
			$whole = $head . $rest;
			$whole = preg_replace_callback(
				'/(REFERENCES\s+)`([^`]+)`/i',
				function ( $t ) use ( $from, $to, $ignore_case ) {
					return $t[1] . '`' . self::rewrite_table_name( $t[2], $from, $to, $ignore_case ) . '`';
				},
				$whole
			);
			return $whole;
		}

		return $head . $rest;
	}

	/**
	 * Rename the first (backticked or bare) identifier of a string.
	 *
	 * @param string $s           Text starting at the identifier.
	 * @param string $from        Source prefix.
	 * @param string $to          Destination prefix.
	 * @param bool   $ignore_case Case-insensitive match.
	 * @return string
	 */
	private static function rewrite_first_identifier( $s, $from, $to, $ignore_case ) {
		if ( preg_match( '/^`([^`]+)`/', $s, $m ) ) {
			return '`' . self::rewrite_table_name( $m[1], $from, $to, $ignore_case ) . '`' . substr( $s, strlen( $m[0] ) );
		}
		if ( preg_match( '/^([A-Za-z0-9_$]+)/', $s, $m ) ) {
			return self::rewrite_table_name( $m[1], $from, $to, $ignore_case ) . substr( $s, strlen( $m[0] ) );
		}
		return $s;
	}

	/**
	 * Rename a single table name / key name if it starts with the source prefix.
	 *
	 * @param string $name        Name.
	 * @param string $from        Source prefix.
	 * @param string $to          Destination prefix.
	 * @param bool   $ignore_case Case-insensitive match.
	 * @return string
	 */
	public static function rewrite_table_name( $name, $from, $to, $ignore_case = false ) {
		$len = strlen( $from );
		if ( '' === $from || strlen( $name ) < $len ) {
			return $name;
		}
		$head = substr( $name, 0, $len );
		$ok   = $ignore_case ? ( 0 === strcasecmp( $head, $from ) ) : ( $head === $from );
		return $ok ? $to . substr( $name, $len ) : $name;
	}

	/**
	 * Build a SQL CASE-free list of option/meta key pairs that must be renamed
	 * (e.g. EHrxa_capabilities => wp_capabilities).
	 *
	 * @param string $from Source prefix.
	 * @param string $to   Destination prefix.
	 * @return string[] Key suffixes that carry a prefix.
	 */
	public static function prefixed_key_suffixes() {
		return array( 'capabilities', 'user_level', 'user_roles', 'dashboard_quick_press_last_post_id', 'user-settings', 'user-settings-time' );
	}

	/**
	 * Detect the prefix of a SQL dump from its first `<prefix>options` table.
	 *
	 * @param string $sql_file Path to the SQL file.
	 * @return string Detected prefix or ''.
	 */
	public static function detect_prefix_from_sql( $sql_file ) {
		$h = @fopen( $sql_file, 'rb' );
		if ( ! $h ) {
			return '';
		}
		$found = '';
		$read  = 0;
		while ( ! feof( $h ) && $read < 64 * 1048576 ) {
			$line  = fgets( $h, 1048576 );
			$read += strlen( $line );
			if ( preg_match( '/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`([A-Za-z0-9_$]*)options`/i', $line, $m ) ) {
				$found = $m[1];
				break;
			}
		}
		fclose( $h );
		return $found;
	}
}
