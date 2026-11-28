<?php
/**
 * Serialization-safe search & replace.
 *
 * @package Crateship
 */

namespace Crateship\Services\Migration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces strings in PHP-serialized, JSON-escaped and plain values without
 * corrupting serialized string lengths. Uses `wp search-replace --all-tables
 * --precise` when WP-CLI is available, otherwise a recursive
 * unserialize -> replace -> serialize helper.
 */
class UrlSearchReplace {

	/**
	 * Columns never rewritten (post GUIDs must stay stable).
	 *
	 * @var string[]
	 */
	private static $skip_columns = array( 'guid' );

	/**
	 * Replace in any value.
	 *
	 * @param mixed  $data  Value.
	 * @param string $from  Search.
	 * @param string $to    Replace.
	 * @param int    $depth Recursion guard.
	 * @return mixed
	 */
	public static function replace_value( $data, $from, $to, $depth = 0 ) {
		if ( $depth > 50 || '' === $from ) {
			return $data;
		}

		if ( is_string( $data ) ) {
			if ( self::is_serialized( $data ) ) {
				// Objects can instantiate arbitrary classes on unserialize: never do that here.
				if ( preg_match( '/(^|[;{}])O:\d+:"/', $data ) ) {
					return self::replace_in_raw_serialized( $data, $from, $to );
				}
				$un = @unserialize( $data, array( 'allowed_classes' => false ) );
				if ( false === $un && 'b:0;' !== $data ) {
					return self::replace_in_raw_serialized( $data, $from, $to );
				}
				return serialize( self::replace_value( $un, $from, $to, $depth + 1 ) );
			}
			return self::replace_in_string( $data, $from, $to );
		}

		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[ $k ] = self::replace_value( $v, $from, $to, $depth + 1 );
			}
			return $out;
		}

		if ( is_object( $data ) && ! ( $data instanceof \__PHP_Incomplete_Class ) ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = self::replace_value( $v, $from, $to, $depth + 1 );
			}
		}

		return $data;
	}

	/**
	 * Plain string replace that also handles JSON-escaped slashes (Elementor, blocks).
	 *
	 * @param string $s    Subject.
	 * @param string $from Search.
	 * @param string $to   Replace.
	 * @return string
	 */
	public static function replace_in_string( $s, $from, $to ) {
		if ( false !== strpos( $s, $from ) ) {
			$s = str_replace( $from, $to, $s );
		}
		$jf = str_replace( '/', '\\/', $from );
		if ( $jf !== $from && false !== strpos( $s, $jf ) ) {
			$s = str_replace( $jf, str_replace( '/', '\\/', $to ), $s );
		}
		return $s;
	}

	/**
	 * Fallback for serialized strings that cannot be safely unserialized:
	 * replace in the raw text, then recompute every s:N:"..." length.
	 *
	 * @param string $s    Serialized string.
	 * @param string $from Search.
	 * @param string $to   Replace.
	 * @return string
	 */
	public static function replace_in_raw_serialized( $s, $from, $to ) {
		$new = self::replace_in_string( $s, $from, $to );
		if ( $new === $s ) {
			return $s;
		}
		return preg_replace_callback(
			'/s:\d+:"(.*?)";(?=\}|[abdiNOs]:|$)/s',
			function ( $m ) {
				return 's:' . strlen( $m[1] ) . ':"' . $m[1] . '";';
			},
			$new
		);
	}

	/**
	 * Is the string PHP-serialized data?
	 *
	 * @param string $data String.
	 * @return bool
	 */
	public static function is_serialized( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}
		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		return (bool) preg_match( '/^(?:[aOs]:\d+:.*[;}]|[bid]:[0-9.E+\-]+;)$/s', $data );
	}

	/**
	 * Run the replacement over every prefixed table in the database.
	 *
	 * @param string[] $pairs  Map of search => replace.
	 * @param string   $prefix Only tables starting with this prefix.
	 * @param callable $log    Optional logger( $message ).
	 * @return array Stats: tables, rows, cells.
	 */
	public static function run_on_database( array $pairs, $prefix, $log = null ) {
		global $wpdb;

		$pairs = array_filter(
			$pairs,
			function ( $to, $from ) {
				return '' !== $from && $from !== $to;
			},
			ARRAY_FILTER_USE_BOTH
		);
		$stats = array( 'tables' => 0, 'rows' => 0, 'cells' => 0, 'method' => 'php' );
		if ( empty( $pairs ) ) {
			return $stats;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		if ( self::run_with_wp_cli( $pairs ) ) {
			$stats['method'] = 'wp-cli';
			return $stats;
		}

		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $tables as $table ) {
			$r = self::process_table( $table, $pairs );
			$stats['tables']++;
			$stats['rows']  += $r['rows'];
			$stats['cells'] += $r['cells'];
			if ( is_callable( $log ) && $r['rows'] ) {
				call_user_func( $log, sprintf( 'search-replace %s: %d rows updated', $table, $r['rows'] ) );
			}
		}
		return $stats;
	}

	/**
	 * Use WP-CLI when this code runs inside it.
	 *
	 * @param string[] $pairs Pairs.
	 * @return bool True when WP-CLI handled everything.
	 */
	private static function run_with_wp_cli( array $pairs ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return false;
		}
		try {
			foreach ( $pairs as $from => $to ) {
				\WP_CLI::runcommand(
					'search-replace ' . escapeshellarg( $from ) . ' ' . escapeshellarg( $to ) . ' --all-tables --precise --skip-columns=guid',
					array( 'launch' => false, 'exit_error' => false )
				);
			}
			return true;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Process one table.
	 *
	 * @param string   $table Table.
	 * @param string[] $pairs Pairs.
	 * @return array rows, cells.
	 */
	private static function process_table( $table, array $pairs ) {
		global $wpdb;
		$out  = array( 'rows' => 0, 'cells' => 0 );
		$cols = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		if ( empty( $cols ) ) {
			return $out;
		}

		$text = array();
		$pk   = array();
		foreach ( $cols as $c ) {
			if ( 'PRI' === $c['Key'] ) {
				$pk[] = $c['Field'];
			}
			if ( preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|json)/i', $c['Type'] ) && ! in_array( $c['Field'], self::$skip_columns, true ) ) {
				$text[] = $c['Field'];
			}
		}
		if ( empty( $text ) ) {
			return $out;
		}

		// Match plain and JSON-escaped forms in SQL to limit rows fetched.
		$likes = array();
		foreach ( array_keys( $pairs ) as $from ) {
			$likes[] = '%' . $wpdb->esc_like( $from ) . '%';
			$jf      = str_replace( '/', '\\/', $from );
			if ( $jf !== $from ) {
				$likes[] = '%' . $wpdb->esc_like( $jf ) . '%';
			}
		}
		$conds = array();
		foreach ( $text as $col ) {
			foreach ( $likes as $like ) {
				$conds[] = $wpdb->prepare( "`{$col}` LIKE %s", $like );
			}
		}
		$where = '(' . implode( ' OR ', $conds ) . ')';

		$select = '`' . implode( '`,`', array_unique( array_merge( $pk, $text ) ) ) . '`';
		$order  = $pk ? ' ORDER BY `' . implode( '`,`', $pk ) . '`' : '';
		$batch  = 200;
		$offset = 0;

		while ( true ) {
			$rows = $wpdb->get_results( "SELECT {$select} FROM `{$table}` WHERE {$where}{$order} LIMIT {$batch} OFFSET {$offset}", ARRAY_A );
			if ( empty( $rows ) ) {
				break;
			}
			$stay = 0;
			foreach ( $rows as $row ) {
				$update = array();
				foreach ( $text as $col ) {
					if ( null === $row[ $col ] || '' === $row[ $col ] ) {
						continue;
					}
					$val = $row[ $col ];
					foreach ( $pairs as $from => $to ) {
						$val = self::replace_value( $val, $from, $to );
					}
					if ( $val !== $row[ $col ] ) {
						$update[ $col ] = $val;
						$out['cells']++;
					}
				}
				if ( $update ) {
					$wh = array();
					if ( $pk ) {
						foreach ( $pk as $k ) {
							$wh[ $k ] = $row[ $k ];
						}
					} else {
						// No primary key: address the row by its old text values.
						foreach ( array_keys( $update ) as $k ) {
							$wh[ $k ] = $row[ $k ];
						}
					}
					$wpdb->update( $table, $update, $wh );
					$out['rows']++;
					// Row still matches the filter after update (replacement contains the search) -> keep offset.
					foreach ( $update as $col => $v ) {
						foreach ( array_keys( $pairs ) as $from ) {
							if ( false !== strpos( $v, $from ) ) {
								$stay++;
								break 2;
							}
						}
					}
				} else {
					$stay++;
				}
			}
			$offset += $stay;
			if ( count( $rows ) < $batch ) {
				break;
			}
		}

		return $out;
	}
}
