<?php
/**
 * SqlFileReader
 *
 * Reads SQL dump files incrementally using generator pattern.
 * Supports large files (>5GB) without loading into memory.
 *
 * @package Crateship\Services\Import
 */

namespace Crateship\Services\Import;

use Crateship\Exceptions\ImportException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SqlFileReader Class
 */
class SqlFileReader {

	/**
	 * File handle.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * File path.
	 *
	 * @var string
	 */
	private $file_path;

	/**
	 * Buffer size for reading (8KB).
	 *
	 * @var int
	 */
	private $buffer_size = 8192;

	/**
	 * Current buffer.
	 *
	 * @var string
	 */
	private $buffer = '';

	/**
	 * Buffer position.
	 *
	 * @var int
	 */
	private $buffer_pos = 0;

	/**
	 * Current statement being built.
	 *
	 * @var string
	 */
	private $current_statement = '';

	/**
	 * Skip comments.
	 *
	 * @var bool
	 */
	private $skip_comments = true;

	/**
	 * In multiline comment.
	 *
	 * @var bool
	 */
	private $in_multiline_comment = false;

	/**
	 * In single-line comment.
	 *
	 * @var bool
	 */
	private $in_singleline_comment = false;

	/**
	 * In string literal.
	 *
	 * @var bool
	 */
	private $in_string = false;

	/**
	 * String delimiter.
	 *
	 * @var string
	 */
	private $string_delimiter = '';

	/**
	 * Whether the current character is escaped by a preceding, unescaped
	 * backslash (MySQL/mysqldump-style escaping, e.g. \' inside a string).
	 * Without tracking this, a single apostrophe in any exported text value
	 * (titles, URLs, content — virtually guaranteed somewhere in a real
	 * site) desyncs in_string for the rest of the file, silently merging,
	 * truncating, or dropping arbitrary statements downstream.
	 *
	 * @var bool
	 */
	private $escaped = false;

	/**
	 * Statement count.
	 *
	 * @var int
	 */
	private $statement_count = 0;

	/**
	 * Constructor.
	 *
	 * @param string $file_path Path to SQL file.
	 * @throws ImportException If file cannot be opened.
	 */
	public function __construct( $file_path ) {
		$this->file_path = $file_path;

		if ( ! file_exists( $file_path ) ) {
			throw new ImportException( sprintf( 'SQL file does not exist: %s', $file_path ), 3001 );
		}

		if ( ! is_readable( $file_path ) ) {
			throw new ImportException( sprintf( 'SQL file is not readable: %s', $file_path ), 3001 );
		}

		$this->handle = fopen( $file_path, 'rb' );

		if ( $this->handle === false ) {
			throw new ImportException( sprintf( 'Failed to open SQL file: %s', $file_path ), 3002 );
		}

		// File is opened in binary mode ('rb'), so bytes (including UTF-8
		// multi-byte sequences) are read through untouched without any
		// additional encoding step.
	}

	/**
	 * Set buffer size.
	 *
	 * @param int $size Buffer size in bytes.
	 * @return void
	 */
	public function set_buffer_size( $size ) {
		$this->buffer_size = max( 1024, intval( $size ) );
	}

	/**
	 * Set skip comments.
	 *
	 * @param bool $skip Whether to skip comments.
	 * @return void
	 */
	public function set_skip_comments( $skip ) {
		$this->skip_comments = (bool) $skip;
	}

	/**
	 * Get SQL statements as generator.
	 *
	 * @return \Generator SQL statements.
	 */
	public function get_statements() {
		$this->reset_state();

		while ( ! feof( $this->handle ) || ! empty( $this->buffer ) ) {
			// Refill buffer if needed.
			if ( $this->buffer_pos >= strlen( $this->buffer ) ) {
				$this->refill_buffer();
			}

			if ( empty( $this->buffer ) && feof( $this->handle ) ) {
				break;
			}

			// Process character by character.
			$char = $this->buffer[ $this->buffer_pos ];
			$this->buffer_pos++;

			// Skip comments if enabled.
			if ( $this->skip_comments ) {
				if ( $this->process_comment( $char ) ) {
					continue;
				}
			}

			// Handle string literals.
			$this->process_string( $char );

			// Add character to current statement.
			$this->current_statement .= $char;

			// Check for statement delimiter (semicolon) outside strings/comments.
			if ( $char === ';' && ! $this->in_string && ! $this->in_multiline_comment && ! $this->in_singleline_comment ) {
				// Yield the complete statement.
				$statement = trim( $this->current_statement );

				if ( ! empty( $statement ) ) {
					$this->statement_count++;
					yield $statement;
				}

				// Reset for next statement.
				$this->current_statement = '';
			}
		}

		// Yield any remaining statement.
		if ( ! empty( $this->current_statement ) ) {
			$statement = trim( $this->current_statement );
			if ( ! empty( $statement ) ) {
				$this->statement_count++;
				yield $statement;
			}
		}
	}

	/**
	 * Process comment detection.
	 *
	 * @param string $char Current character.
	 * @return bool True if character should be skipped.
	 */
	private function process_comment( $char ) {
		// Check for multiline comment start.
		if ( ! $this->in_multiline_comment && ! $this->in_singleline_comment && ! $this->in_string ) {
			if ( $char === '/' && $this->peek_char() === '*' ) {
				$this->in_multiline_comment = true;
				$this->buffer_pos++; // Skip the '*'
				return true;
			}

			// Check for single-line comment.
			if ( $char === '-' && $this->peek_char() === '-' ) {
				$this->in_singleline_comment = true;
				$this->buffer_pos++; // Skip the second '-'
				return true;
			}

			// Check for hash comment.
			if ( $char === '#' ) {
				$this->in_singleline_comment = true;
				return true;
			}
		}

		// End multiline comment.
		if ( $this->in_multiline_comment ) {
			if ( $char === '*' && $this->peek_char() === '/' ) {
				$this->in_multiline_comment = false;
				$this->buffer_pos++; // Skip the '/'
				return true;
			}
			return true; // Skip all characters in multiline comment
		}

		// End single-line comment.
		if ( $this->in_singleline_comment ) {
			if ( $char === "\n" || $char === "\r" ) {
				$this->in_singleline_comment = false;
				return true;
			}
			return true; // Skip all characters in single-line comment
		}

		return false;
	}

	/**
	 * Process string literal detection.
	 *
	 * @param string $char Current character.
	 * @return void
	 */
	private function process_string( $char ) {
		if ( $this->in_multiline_comment || $this->in_singleline_comment ) {
			return;
		}

		// If we're inside a string and the previous character was an
		// unescaped backslash, this character is a literal escaped
		// character (e.g. the ' in \') — it can never start/end the
		// string, regardless of what it is.
		if ( $this->in_string && $this->escaped ) {
			$this->escaped = false;
			return;
		}

		// A backslash inside a string starts an escape sequence: the next
		// character is literal, even if it's the string delimiter itself.
		// This is the standard mysqldump/$wpdb->escape() escaping style,
		// distinct from (and in addition to) doubled-delimiter escaping.
		if ( $this->in_string && $char === '\\' ) {
			$this->escaped = true;
			return;
		}

		// Check for string start/end.
		if ( $char === "'" || $char === '"' || $char === '`' ) {
			if ( ! $this->in_string ) {
				// Start string.
				$this->in_string = true;
				$this->string_delimiter = $char;
			} elseif ( $char === $this->string_delimiter ) {
				// Check for doubled-delimiter escaping (SQL-standard style).
				if ( $this->peek_char() === $char ) {
					// Escaped delimiter, skip next character.
					$this->buffer_pos++;
				} else {
					// End string.
					$this->in_string = false;
					$this->string_delimiter = '';
				}
			}
		}
	}

	/**
	 * Peek at next character.
	 *
	 * @return string Next character or empty string.
	 */
	private function peek_char() {
		if ( $this->buffer_pos < strlen( $this->buffer ) ) {
			return $this->buffer[ $this->buffer_pos ];
		}

		// Try to read more data to peek.
		$next_chunk = fread( $this->handle, 1 );
		if ( $next_chunk !== false && ! empty( $next_chunk ) ) {
			$this->buffer .= $next_chunk;
			return $next_chunk;
		}

		return '';
	}

	/**
	 * Refill buffer from file.
	 *
	 * @return void
	 */
	private function refill_buffer() {
		// Move remaining data to start of buffer.
		if ( $this->buffer_pos < strlen( $this->buffer ) ) {
			$this->buffer = substr( $this->buffer, $this->buffer_pos );
		} else {
			$this->buffer = '';
		}

		$this->buffer_pos = 0;

		// Read more data.
		$chunk = fread( $this->handle, $this->buffer_size );

		if ( $chunk !== false ) {
			$this->buffer .= $chunk;
		}
	}

	/**
	 * Reset parsing state.
	 *
	 * @return void
	 */
	private function reset_state() {
		$this->buffer = '';
		$this->buffer_pos = 0;
		$this->current_statement = '';
		$this->in_multiline_comment = false;
		$this->in_singleline_comment = false;
		$this->in_string = false;
		$this->string_delimiter = '';
		$this->escaped = false;
		$this->statement_count = 0;

		// Reset file pointer.
		if ( rewind( $this->handle ) === false ) {
			fclose( $this->handle );
			$this->handle = fopen( $this->file_path, 'rb' );
		}
	}

	/**
	 * Get statement count.
	 *
	 * @return int Number of statements read.
	 */
	public function get_statement_count() {
		return $this->statement_count;
	}

	/**
	 * Get file size.
	 *
	 * @return int File size in bytes.
	 */
	public function get_file_size() {
		return filesize( $this->file_path );
	}

	/**
	 * Get file path.
	 *
	 * @return string File path.
	 */
	public function get_file_path() {
		return $this->file_path;
	}

	/**
	 * Close file handle.
	 *
	 * @return void
	 */
	public function close() {
		if ( $this->handle ) {
			fclose( $this->handle );
			$this->handle = null;
		}
	}

	/**
	 * Destructor.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Count statements in file.
	 *
	 * @return int Number of statements.
	 */
	public function count_statements() {
		$count = 0;
		foreach ( $this->get_statements() as $statement ) {
			$count++;
		}
		return $count;
	}

	/**
	 * Read all statements into array (use with caution for large files).
	 *
	 * @return array All statements.
	 */
	public function get_all_statements() {
		return iterator_to_array( $this->get_statements() );
	}

	/**
	 * Check if file is open.
	 *
	 * @return bool True if open.
	 */
	public function is_open() {
		return $this->handle !== null;
	}
}
