<?php
/**
 * SqlParser
 *
 * Parses SQL statements into structured objects.
 *
 * @package Crateship\Services\Import
 */

namespace Crateship\Services\Import;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SqlParser Class
 */
class SqlParser {

	/**
	 * Supported statement types.
	 *
	 * @var array
	 */
	private $supported_types = array(
		'CREATE_TABLE',
		'INSERT',
		'ALTER_TABLE',
		'LOCK_TABLES',
		'UNLOCK_TABLES',
	);

	/**
	 * Parse SQL statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object|null Statement object or null if unsupported.
	 */
	public function parse( $sql ) {
		$sql = trim( $sql );

		if ( empty( $sql ) ) {
			return null;
		}

		// Keep the ORIGINAL statement for execution: collapsing whitespace would
		// corrupt newlines/tabs/multiple spaces inside string literals (post
		// content, serialized data lengths).
		$original = $sql;

		// Normalized copy is used only for type detection / metadata parsing.
		$sql = preg_replace( '/\s+/', ' ', $sql );

		// Determine statement type.
		$type = $this->detect_statement_type( $sql );

		if ( ! $type ) {
			return null;
		}

		// Parse based on type.
		switch ( $type ) {
			case 'DROP_TABLE':
				$parsed = $this->parse_drop_table( $sql );
				break;
			case 'CREATE_TABLE':
				$parsed = $this->parse_create_table( $sql );
				break;
			case 'INSERT':
				$parsed = $this->parse_insert( $sql );
				break;
			case 'ALTER_TABLE':
				$parsed = $this->parse_alter_table( $sql );
				break;
			case 'LOCK_TABLES':
				$parsed = $this->parse_lock_tables( $sql );
				break;
			case 'UNLOCK_TABLES':
				$parsed = $this->parse_unlock_tables( $sql );
				break;
			default:
				return null;
		}

		if ( is_object( $parsed ) && isset( $parsed->raw ) ) {
			$parsed->raw = $original;
		}

		return $parsed;
	}

	/**
	 * Detect statement type.
	 *
	 * @param string $sql SQL statement.
	 * @return string|null Statement type.
	 */
	private function detect_statement_type( $sql ) {
		$upper_sql = strtoupper( $sql );

		// DROP TABLE
		if ( preg_match( '/^DROP\s+(TEMPORARY\s+)?TABLE\s+(IF\s+EXISTS\s+)?`?(\w+)`?/i', $sql ) ) {
			return 'DROP_TABLE';
		}

		// CREATE TABLE
		if ( preg_match( '/^CREATE\s+(TEMPORARY\s+)?TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $sql ) ) {
			return 'CREATE_TABLE';
		}

		// INSERT
		if ( preg_match( '/^INSERT\s+(INTO\s+)?`?(\w+)`?/i', $sql ) ) {
			return 'INSERT';
		}

		// ALTER TABLE
		if ( preg_match( '/^ALTER\s+TABLE\s+`?(\w+)`?/i', $sql ) ) {
			return 'ALTER_TABLE';
		}

		// LOCK TABLES
		if ( preg_match( '/^LOCK\s+TABLES/i', $sql ) ) {
			return 'LOCK_TABLES';
		}

		// UNLOCK TABLES
		if ( preg_match( '/^UNLOCK\s+TABLES/i', $sql ) ) {
			return 'UNLOCK_TABLES';
		}

		return null;
	}

	/**
	 * Parse DROP TABLE statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object Statement object.
	 */
	private function parse_drop_table( $sql ) {
		$statement = (object) array(
			'type' => 'DROP_TABLE',
			'table_name' => '',
			'if_exists' => false,
			'raw' => $sql,
		);

		if ( preg_match( '/DROP\s+(TEMPORARY\s+)?TABLE\s+(IF\s+EXISTS\s+)?`?(\w+)`?/i', $sql, $matches ) ) {
			$statement->if_exists = ! empty( $matches[2] );
			$statement->table_name = $matches[3];
		}

		return $statement;
	}

	/**
	 * Parse CREATE TABLE statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object Statement object.
	 */
	private function parse_create_table( $sql ) {
		$statement = (object) array(
			'type' => 'CREATE_TABLE',
			'table_name' => '',
			'temporary' => false,
			'if_not_exists' => false,
			'columns' => array(),
			'primary_key' => array(),
			'unique_keys' => array(),
			'indexes' => array(),
			'foreign_keys' => array(),
			'engine' => null,
			'charset' => null,
			'collation' => null,
			'auto_increment' => null,
			'comment' => null,
			'raw' => $sql,
		);

		// Extract table name.
		if ( preg_match( '/CREATE\s+(TEMPORARY\s+)?TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $sql, $matches ) ) {
			$statement->temporary = ! empty( $matches[1] );
			$statement->if_not_exists = ! empty( $matches[2] );
			$statement->table_name = $matches[3];
		}

		// Extract table options.
		$statement->engine = $this->extract_table_option( $sql, 'ENGINE' );
		$statement->charset = $this->extract_table_option( $sql, 'CHARSET' );
		$statement->collation = $this->extract_table_option( $sql, 'COLLATE' );
		$statement->auto_increment = $this->extract_table_option( $sql, 'AUTO_INCREMENT' );
		$statement->comment = $this->extract_table_option( $sql, 'COMMENT' );

		// Extract columns and constraints.
		$this->parse_table_definition( $sql, $statement );

		return $statement;
	}

	/**
	 * Parse INSERT statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object Statement object.
	 */
	private function parse_insert( $sql ) {
		$statement = (object) array(
			'type' => 'INSERT',
			'table_name' => '',
			'columns' => array(),
			'values' => array(),
			'ignore' => false,
			'delayed' => false,
			'priority' => false,
			'on_duplicate' => null,
			'raw' => $sql,
		);

		// Extract table name.
		if ( preg_match( '/INSERT\s+(IGNORE\s+)?(DELAYED\s+)?(LOW_PRIORITY\s+)?INTO\s+`?(\w+)`?/i', $sql, $matches ) ) {
			$statement->ignore = ! empty( $matches[1] );
			$statement->delayed = ! empty( $matches[2] );
			$statement->priority = ! empty( $matches[3] );
			$statement->table_name = $matches[4];
		}

		// Extract columns.
		if ( preg_match( '/\(([^)]+)\)\s*VALUES/i', $sql, $matches ) ) {
			$columns_str = $matches[1];
			$statement->columns = $this->parse_column_list( $columns_str );
		}

		// Extract values.
		if ( preg_match( '/VALUES\s*\((.+)\)$/is', $sql, $matches ) ) {
			$values_str = $matches[1];
			$statement->values = $this->parse_values( $values_str );
		}

		// Check for ON DUPLICATE KEY UPDATE.
		if ( preg_match( '/ON\s+DUPLICATE\s+KEY\s+UPDATE\s+(.+)$/is', $sql, $matches ) ) {
			$statement->on_duplicate = trim( $matches[1] );
		}

		return $statement;
	}

	/**
	 * Parse ALTER TABLE statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object Statement object.
	 */
	private function parse_alter_table( $sql ) {
		$statement = (object) array(
			'type' => 'ALTER_TABLE',
			'table_name' => '',
			'actions' => array(),
			'raw' => $sql,
		);

		// Extract table name.
		if ( preg_match( '/ALTER\s+TABLE\s+`?(\w+)`?/i', $sql, $matches ) ) {
			$statement->table_name = $matches[1];
		}

		// Extract actions.
		$actions = $this->parse_alter_actions( $sql );
		$statement->actions = $actions;

		return $statement;
	}

	/**
	 * Parse LOCK TABLES statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object Statement object.
	 */
	private function parse_lock_tables( $sql ) {
		$statement = (object) array(
			'type' => 'LOCK_TABLES',
			'tables' => array(),
			'raw' => $sql,
		);

		// Extract table locks.
		if ( preg_match_all('/`?(\w+)`?\s+(READ|WRITE)/i', $sql, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$statement->tables[] = (object) array(
					'table_name' => $match[1],
					'lock_type' => strtoupper( $match[2] ),
				);
			}
		}

		return $statement;
	}

	/**
	 * Parse UNLOCK TABLES statement.
	 *
	 * @param string $sql SQL statement.
	 * @return object Statement object.
	 */
	private function parse_unlock_tables( $sql ) {
		return (object) array(
			'type' => 'UNLOCK_TABLES',
			'raw' => $sql,
		);
	}

	/**
	 * Extract table option.
	 *
	 * @param string $sql SQL statement.
	 * @param string $option Option name.
	 * @return string|null Option value.
	 */
	private function extract_table_option( $sql, $option ) {
		$pattern = '/' . preg_quote( $option, '/' ) . '\s*=\s*([^\s,)]+)/i';
		if ( preg_match( $pattern, $sql, $matches ) ) {
			return trim( $matches[1], '`"\'' );
		}
		return null;
	}

	/**
	 * Parse table definition.
	 *
	 * @param string $sql SQL statement.
	 * @param object $statement Statement object.
	 * @return void
	 */
	private function parse_table_definition( $sql, $statement ) {
		// Extract content between parentheses.
		if ( ! preg_match( '/\((.+)\)\s*(ENGINE|CHARSET|COLLATE|AUTO_INCREMENT|COMMENT|$)/is', $sql, $matches ) ) {
			return;
		}

		$definition = $matches[1];

		// Split by comma, but respect nested parentheses.
		$parts = $this->split_by_comma( $definition );

		foreach ( $parts as $part ) {
			$part = trim( $part );

			// Check for PRIMARY KEY.
			if ( preg_match( '/PRIMARY\s+KEY\s*\(([^)]+)\)/i', $part, $matches ) ) {
				$statement->primary_key = $this->parse_column_list( $matches[1] );
				continue;
			}

			// Check for UNIQUE KEY.
			if ( preg_match( '/UNIQUE\s+KEY\s+`?(\w+)`?\s*\(([^)]+)\)/i', $part, $matches ) ) {
				$statement->unique_keys[] = (object) array(
					'name' => $matches[1],
					'columns' => $this->parse_column_list( $matches[2] ),
				);
				continue;
			}

			// Check for INDEX/KEY.
			if ( preg_match('/(?:INDEX|KEY)\s+`?(\w+)`?\s*\(([^)]+)\)/i', $part, $matches ) ) {
				$statement->indexes[] = (object) array(
					'name' => $matches[1],
					'columns' => $this->parse_column_list( $matches[2] ),
				);
				continue;
			}

			// Check for FOREIGN KEY.
			if ( preg_match( '/FOREIGN\s+KEY\s+\(`?(\w+)`?\)\s+REFERENCES\s+`?(\w+)`?\s*\(`?(\w+)`?\)/i', $part, $matches ) ) {
				$statement->foreign_keys[] = (object) array(
					'column' => $matches[1],
					'ref_table' => $matches[2],
					'ref_column' => $matches[3],
				);
				continue;
			}

			// Assume it's a column definition.
			$column = $this->parse_column_definition( $part );
			if ( $column ) {
				$statement->columns[] = $column;
			}
		}
	}

	/**
	 * Parse column definition.
	 *
	 * @param string $definition Column definition.
	 * @return object|null Column object.
	 */
	private function parse_column_definition( $definition ) {
		if ( ! preg_match( '/^`?(\w+)`?\s+(\w+)(?:\(([^)]+)\))?/i', $definition, $matches ) ) {
			return null;
		}

		$column = (object) array(
			'name' => $matches[1],
			'type' => strtoupper( $matches[2] ),
			'length' => isset( $matches[3] ) ? $matches[3] : null,
			'nullable' => false,
			'default' => null,
			'auto_increment' => false,
			'unsigned' => false,
			'comment' => null,
		);

		// Check for NOT NULL.
		$column->nullable = ! preg_match( '/NOT\s+NULL/i', $definition );

		// Check for AUTO_INCREMENT.
		$column->auto_increment = preg_match( '/AUTO_INCREMENT/i', $definition ) === 1;

		// Check for UNSIGNED.
		$column->unsigned = preg_match( '/UNSIGNED/i', $definition ) === 1;

		// Extract default value.
		if ( preg_match( '/DEFAULT\s+([^\s,)]+)/i', $definition, $matches ) ) {
			$column->default = trim( $matches[1], '`"\'' );
		}

		// Extract comment.
		if ( preg_match( '/COMMENT\s+[\'"]([^\'"]+)[\'"]/i', $definition, $matches ) ) {
			$column->comment = $matches[1];
		}

		return $column;
	}

	/**
	 * Parse column list.
	 *
	 * @param string $list Column list string.
	 * @return array Column names.
	 */
	private function parse_column_list( $list ) {
		$columns = array();
		$parts = $this->split_by_comma( $list );

		foreach ( $parts as $part ) {
			$column = trim( $part, '`\'"' );
			if ( ! empty( $column ) ) {
				$columns[] = $column;
			}
		}

		return $columns;
	}

	/**
	 * Parse values.
	 *
	 * @param string $values Values string.
	 * @return array Values.
	 */
	private function parse_values( $values ) {
		// Simple parsing - split by comma, respecting strings.
		$result = array();
		$current = '';
		$in_string = false;
		$string_delimiter = '';

		for ( $i = 0; $i < strlen( $values ); $i++ ) {
			$char = $values[ $i ];

			if ( ! $in_string && ( $char === "'" || $char === '"' || $char === '`' ) ) {
				$in_string = true;
				$string_delimiter = $char;
				$current .= $char;
			} elseif ( $in_string && $char === $string_delimiter ) {
				// Check for escaped delimiter.
				if ( isset( $values[ $i + 1 ] ) && $values[ $i + 1 ] === $char ) {
					$current .= $char . $char;
					$i++;
				} else {
					$in_string = false;
					$current .= $char;
				}
			} elseif ( ! $in_string && $char === ',' ) {
				$result[] = trim( $current );
				$current = '';
			} else {
				$current .= $char;
			}
		}

		if ( ! empty( $current ) ) {
			$result[] = trim( $current );
		}

		return $result;
	}

	/**
	 * Parse ALTER TABLE actions.
	 *
	 * @param string $sql SQL statement.
	 * @return array Actions.
	 */
	private function parse_alter_actions( $sql ) {
		$actions = array();

		// Remove ALTER TABLE part.
		$sql = preg_replace( '/^ALTER\s+TABLE\s+`?\w+`?\s+/i', '', $sql );

		// Split by comma, respecting parentheses.
		$parts = $this->split_by_comma( $sql );

		foreach ( $parts as $part ) {
			$action = trim( $part );

			if ( empty( $action ) ) {
				continue;
			}

			$actions[] = (object) array(
				'action' => $action,
				'type' => $this->detect_alter_action_type( $action ),
			);
		}

		return $actions;
	}

	/**
	 * Detect ALTER action type.
	 *
	 * @param string $action Action string.
	 * @return string Action type.
	 */
	private function detect_alter_action_type( $action ) {
		$upper = strtoupper( $action );

		if ( strpos( $upper, 'ADD COLUMN' ) === 0 ) {
			return 'ADD_COLUMN';
		}
		if ( strpos( $upper, 'ADD INDEX' ) === 0 || strpos( $upper, 'ADD KEY' ) === 0 ) {
			return 'ADD_INDEX';
		}
		if ( strpos( $upper, 'ADD PRIMARY KEY' ) === 0 ) {
			return 'ADD_PRIMARY_KEY';
		}
		if ( strpos( $upper, 'ADD FOREIGN KEY' ) === 0 ) {
			return 'ADD_FOREIGN_KEY';
		}
		if ( strpos( $upper, 'DROP COLUMN' ) === 0 || strpos( $upper, 'DROP' ) === 0 ) {
			return 'DROP_COLUMN';
		}
		if ( strpos( $upper, 'MODIFY COLUMN' ) === 0 || strpos( $upper, 'MODIFY' ) === 0 ) {
			return 'MODIFY_COLUMN';
		}
		if ( strpos( $upper, 'CHANGE COLUMN' ) === 0 || strpos( $upper, 'CHANGE' ) === 0 ) {
			return 'CHANGE_COLUMN';
		}
		if ( strpos( $upper, 'RENAME' ) === 0 ) {
			return 'RENAME';
		}

		return 'UNKNOWN';
	}

	/**
	 * Split string by comma, respecting nested parentheses.
	 *
	 * @param string $string Input string.
	 * @return array Parts.
	 */
	private function split_by_comma( $string ) {
		$result = array();
		$current = '';
		$paren_depth = 0;

		for ( $i = 0; $i < strlen( $string ); $i++ ) {
			$char = $string[ $i ];

			if ( $char === '(' ) {
				$paren_depth++;
				$current .= $char;
			} elseif ( $char === ')' ) {
				$paren_depth--;
				$current .= $char;
			} elseif ( $char === ',' && $paren_depth === 0 ) {
				$result[] = trim( $current );
				$current = '';
			} else {
				$current .= $char;
			}
		}

		if ( ! empty( $current ) ) {
			$result[] = trim( $current );
		}

		return $result;
	}

	/**
	 * Check if statement type is supported.
	 *
	 * @param string $type Statement type.
	 * @return bool True if supported.
	 */
	public function is_supported( $type ) {
		return in_array( $type, $this->supported_types, true );
	}

	/**
	 * Get supported statement types.
	 *
	 * @return array Supported types.
	 */
	public function get_supported_types() {
		return $this->supported_types;
	}
}
