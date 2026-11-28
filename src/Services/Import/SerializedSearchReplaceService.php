<?php
/**
 * SerializedSearchReplaceService
 *
 * Performs search and replace operations on serialized data.
 *
 * @package Crateship\Services\Import
 */

namespace Crateship\Services\Import;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SerializedSearchReplaceService Class
 */
class SerializedSearchReplaceService {

	/**
	 * Search patterns.
	 *
	 * @var array
	 */
	private $search_patterns = array();

	/**
	 * Replacement patterns.
	 *
	 * @var array
	 */
	private $replace_patterns = array();

	/**
	 * Whether to preserve object types.
	 *
	 * @var bool
	 */
	private $preserve_objects = true;

	/**
	 * Maximum recursion depth.
	 *
	 * @var int
	 */
	private $max_recursion_depth = 50;

	/**
	 * Current recursion depth.
	 *
	 * @var int
	 */
	private $current_recursion_depth = 0;

	/**
	 * Replacement statistics.
	 *
	 * @var array
	 */
	private $stats = array(
		'total_replacements' => 0,
		'serialized_processed' => 0,
		'arrays_processed' => 0,
		'objects_processed' => 0,
		'strings_processed' => 0,
	);

	/**
	 * Constructor.
	 *
	 * @param array $search Search patterns.
	 * @param array $replace Replacement patterns.
	 */
	public function __construct( $search = array(), $replace = array() ) {
		$this->set_patterns( $search, $replace );
	}

	/**
	 * Set search and replace patterns.
	 *
	 * @param array $search Search patterns.
	 * @param array $replace Replacement patterns.
	 * @return void
	 */
	public function set_patterns( $search, $replace ) {
		$this->search_patterns = is_array( $search ) ? $search : array( $search );
		$this->replace_patterns = is_array( $replace ) ? $replace : array( $replace );
	}

	/**
	 * Add search and replace pattern.
	 *
	 * @param string $search Search pattern.
	 * @param string $replace Replacement pattern.
	 * @return void
	 */
	public function add_pattern( $search, $replace ) {
		$this->search_patterns[] = $search;
		$this->replace_patterns[] = $replace;
	}

	/**
	 * Set preserve objects.
	 *
	 * @param bool $preserve Whether to preserve object types.
	 * @return void
	 */
	public function set_preserve_objects( $preserve ) {
		$this->preserve_objects = (bool) $preserve;
	}

	/**
	 * Set maximum recursion depth.
	 *
	 * @param int $depth Maximum depth.
	 * @return void
	 */
	public function set_max_recursion_depth( $depth ) {
		$this->max_recursion_depth = max( 1, intval( $depth ) );
	}

	/**
	 * Replace in string.
	 *
	 * @param string $string Input string.
	 * @return string Replaced string.
	 */
	public function replace_in_string( $string ) {
		if ( ! is_string( $string ) ) {
			return $string;
		}

		$result = $string;
		$count = 0;

		foreach ( $this->search_patterns as $index => $search ) {
			if ( isset( $this->replace_patterns[ $index ] ) ) {
				$result = str_replace( $search, $this->replace_patterns[ $index ], $result, $count );
				$this->stats['total_replacements'] += $count;
			}
		}

		if ( $result !== $string ) {
			$this->stats['strings_processed']++;
		}

		return $result;
	}

	/**
	 * Replace in serialized string.
	 *
	 * @param string $serialized Serialized data.
	 * @return string Replaced serialized data.
	 */
	public function replace_in_serialized( $serialized ) {
		if ( ! is_string( $serialized ) || empty( $serialized ) ) {
			return $serialized;
		}

		// Check if it's serialized.
		if ( ! $this->is_serialized( $serialized ) ) {
			// Not serialized, do simple string replacement.
			return $this->replace_in_string( $serialized );
		}

		// Unserialize the data.
		$data = $this->safe_unserialize( $serialized );

		if ( $data === false ) {
			// Unserialization failed, do simple string replacement.
			return $this->replace_in_string( $serialized );
		}

		// Process the data structure.
		$this->current_recursion_depth = 0;
		$processed_data = $this->process_data_structure( $data );

		// Re-serialize with correct string lengths.
		$result = $this->safe_serialize( $processed_data );

		$this->stats['serialized_processed']++;

		return $result;
	}

	/**
	 * Process data structure recursively.
	 *
	 * @param mixed $data Data structure.
	 * @return mixed Processed data.
	 */
	private function process_data_structure( $data ) {
		$this->current_recursion_depth++;

		if ( $this->current_recursion_depth > $this->max_recursion_depth ) {
			return $data;
		}

		// Handle strings.
		if ( is_string( $data ) ) {
			return $this->replace_in_string( $data );
		}

		// Handle arrays.
		if ( is_array( $data ) ) {
			$this->stats['arrays_processed']++;
			return $this->process_array( $data );
		}

		// Handle objects.
		if ( is_object( $data ) ) {
			$this->stats['objects_processed']++;
			return $this->process_object( $data );
		}

		// Handle other types (int, float, bool, null).
		return $data;
	}

	/**
	 * Process array recursively.
	 *
	 * @param array $array Input array.
	 * @return array Processed array.
	 */
	private function process_array( $array ) {
		$result = array();

		foreach ( $array as $key => $value ) {
			// Process key if it's a string.
			if ( is_string( $key ) ) {
				$key = $this->replace_in_string( $key );
			}

			// Process value.
			$result[ $key ] = $this->process_data_structure( $value );
		}

		return $result;
	}

	/**
	 * Process object safely.
	 *
	 * @param object $object Input object.
	 * @return object Processed object.
	 */
	private function process_object( $object ) {
		if ( $this->preserve_objects ) {
			// Preserve object type by converting to array and back.
			$object_array = (array) $object;
			$processed_array = $this->process_array( $object_array );

			// Reconstruct object.
			return $this->reconstruct_object( $object, $processed_array );
		} else {
			// Convert to stdClass.
			$object_array = (array) $object;
			$processed_array = $this->process_array( $object_array );

			return (object) $processed_array;
		}
	}

	/**
	 * Reconstruct object from processed array.
	 *
	 * @param object $original Original object.
	 * @param array  $processed Processed array.
	 * @return object Reconstructed object.
	 */
	private function reconstruct_object( $original, $processed ) {
		$class = get_class( $original );

		// Try to use reflection to reconstruct.
		try {
			$reflection = new \ReflectionClass( $class );

			if ( $reflection->isInternal() ) {
				// Internal class, convert to stdClass.
				return (object) $processed;
			}

			// Create new instance without calling constructor.
			$instance = $reflection->newInstanceWithoutConstructor();

			// Set properties.
			foreach ( $processed as $key => $value ) {
				// Handle protected/private property naming.
				if ( strpos( $key, "\0" ) === 0 ) {
					$parts = explode( "\0", $key );
					if ( count( $parts ) === 3 ) {
						// Protected/private property.
						$property_name = $parts[2];
						$property = $reflection->getProperty( $property_name );
						// setAccessible() is a no-op since PHP 8.1 and deprecated in 8.5.
						if ( PHP_VERSION_ID < 80100 ) {
							$property->setAccessible( true );
						}
						$property->setValue( $instance, $value );
					}
				} else {
					// Public property.
					$instance->$key = $value;
				}
			}

			return $instance;

		} catch ( \Exception $e ) {
			// Fallback to stdClass.
			return (object) $processed;
		}
	}

	/**
	 * Check if string is serialized.
	 *
	 * @param string $string String to check.
	 * @return bool True if serialized.
	 */
	public function is_serialized( $string ) {
		if ( ! is_string( $string ) ) {
			return false;
		}

		$string = trim( $string );

		if ( empty( $string ) ) {
			return false;
		}

		// Check for serialized format.
		if ( preg_match( '/^([aO]):\d+:/i', $string ) ) {
			return true;
		}

		if ( preg_match( '/^(s|i|d|b|N):/', $string ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Safe unserialize.
	 *
	 * @param string $string Serialized string.
	 * @return mixed Unserialized data or false on failure.
	 */
	public function safe_unserialize( $string ) {
		if ( ! $this->is_serialized( $string ) ) {
			return false;
		}

		// Check for object serialization.
		if ( preg_match( '/^O:\d+:/', $string ) ) {
			// Object serialization - use safer approach.
			return $this->unserialize_object_safely( $string );
		}

		// Regular serialization.
		$result = @unserialize( $string, array( 'allowed_classes' => false ) );

		if ( $result === false && $string !== 'b:0;' ) {
			return false;
		}

		return $result;
	}

	/**
	 * Unserialize object safely.
	 *
	 * @param string $string Serialized object.
	 * @return mixed Unserialized data or false on failure.
	 */
	private function unserialize_object_safely( $string ) {
		// Convert object to array in serialized string.
		$converted = preg_replace( '/^O:\d+:"([^"]+)":/', 'a:', $string );

		if ( $converted === null ) {
			return false;
		}

		$result = @unserialize( $converted, array( 'allowed_classes' => false ) );

		if ( $result === false ) {
			return false;
		}

		return $result;
	}

	/**
	 * Safe serialize.
	 *
	 * @param mixed $data Data to serialize.
	 * @return string Serialized data.
	 */
	public function safe_serialize( $data ) {
		// Use PHP's serialize with proper error handling.
		$result = @serialize( $data );

		if ( $result === false ) {
			// Fallback to JSON if serialization fails.
			return json_encode( $data );
		}

		return $result;
	}

	/**
	 * Replace URLs in data.
	 *
	 * @param mixed  $data Data to process.
	 * @param string $old_url Old URL.
	 * @param string $new_url New URL.
	 * @return mixed Processed data.
	 */
	public function replace_urls( $data, $old_url, $new_url ) {
		$old_patterns = $this->generate_url_patterns( $old_url );
		$new_patterns = $this->generate_url_patterns( $new_url );

		$this->set_patterns( $old_patterns, $new_patterns );

		if ( is_string( $data ) && $this->is_serialized( $data ) ) {
			return $this->replace_in_serialized( $data );
		}

		if ( is_string( $data ) ) {
			return $this->replace_in_string( $data );
		}

		if ( is_array( $data ) || is_object( $data ) ) {
			$this->current_recursion_depth = 0;
			return $this->process_data_structure( $data );
		}

		return $data;
	}

	/**
	 * Replace file paths in data.
	 *
	 * @param mixed  $data Data to process.
	 * @param string $old_path Old path.
	 * @param string $new_path New path.
	 * @return mixed Processed data.
	 */
	public function replace_paths( $data, $old_path, $new_path ) {
		$old_patterns = $this->generate_path_patterns( $old_path );
		$new_patterns = $this->generate_path_patterns( $new_path );

		$this->set_patterns( $old_patterns, $new_patterns );

		if ( is_string( $data ) && $this->is_serialized( $data ) ) {
			return $this->replace_in_serialized( $data );
		}

		if ( is_string( $data ) ) {
			return $this->replace_in_string( $data );
		}

		if ( is_array( $data ) || is_object( $data ) ) {
			$this->current_recursion_depth = 0;
			return $this->process_data_structure( $data );
		}

		return $data;
	}

	/**
	 * Generate URL patterns for replacement.
	 *
	 * @param string $url URL.
	 * @return array Patterns.
	 */
	private function generate_url_patterns( $url ) {
		$patterns = array();

		// Original URL.
		$patterns[] = $url;

		// URL without trailing slash.
		$patterns[] = rtrim( $url, '/' );

		// URL with trailing slash.
		$patterns[] = trailingslashit( $url );

		// URL encoded.
		$patterns[] = urlencode( $url );

		// URL with http/https variations.
		if ( strpos( $url, 'http://' ) === 0 ) {
			$patterns[] = str_replace( 'http://', 'https://', $url );
		} elseif ( strpos( $url, 'https://' ) === 0 ) {
			$patterns[] = str_replace( 'https://', 'http://', $url );
		}

		// Remove duplicates.
		return array_unique( $patterns );
	}

	/**
	 * Generate path patterns for replacement.
	 *
	 * @param string $path Path.
	 * @return array Patterns.
	 */
	private function generate_path_patterns( $path ) {
		$patterns = array();

		// Original path.
		$patterns[] = $path;

		// Path with forward slashes.
		$patterns[] = str_replace( '\\', '/', $path );

		// Path with backslashes.
		$patterns[] = str_replace( '/', '\\', $path );

		// Path without trailing slash.
		$patterns[] = rtrim( $path, '/\\' );

		// Path with trailing slash.
		$patterns[] = trailingslashit( $path );

		// Remove duplicates.
		return array_unique( $patterns );
	}

	/**
	 * Get statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array(
			'total_replacements' => 0,
			'serialized_processed' => 0,
			'arrays_processed' => 0,
			'objects_processed' => 0,
			'strings_processed' => 0,
		);
	}

	/**
	 * Get current recursion depth.
	 *
	 * @return int Current depth.
	 */
	public function get_current_recursion_depth() {
		return $this->current_recursion_depth;
	}

	/**
	 * Check if data contains search patterns.
	 *
	 * @param mixed $data Data to check.
	 * @return bool True if contains patterns.
	 */
	public function contains_patterns( $data ) {
		$string = is_string( $data ) ? $data : serialize( $data );

		foreach ( $this->search_patterns as $pattern ) {
			if ( strpos( $string, $pattern ) !== false ) {
				return true;
			}
		}

		return false;
	}
}
