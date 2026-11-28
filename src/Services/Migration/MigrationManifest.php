<?php
/**
 * Package manifest (manifest.json).
 *
 * @package Crateship
 */

namespace Crateship\Services\Migration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds, writes and reads manifest.json.
 */
class MigrationManifest {

	const FILE = 'manifest.json';

	/**
	 * Build the manifest for the current (source) site.
	 *
	 * @return array
	 */
	public static function build() {
		global $wpdb, $wp_version;
		return array(
			'source_prefix' => $wpdb->prefix,
			'source_url'    => untrailingslashit( get_option( 'siteurl' ) ),
			'source_home'   => untrailingslashit( get_option( 'home' ) ),
			'wp_version'    => isset( $wp_version ) ? $wp_version : get_bloginfo( 'version' ),
			'created_at'    => gmdate( 'c' ),
			'generator'     => 'crateship',
		);
	}

	/**
	 * Write manifest.json into a directory.
	 *
	 * @param string $dir Directory.
	 * @return string Path written.
	 * @throws \RuntimeException On failure.
	 */
	public static function write( $dir ) {
		$path = rtrim( $dir, '/\\' ) . '/' . self::FILE;
		$json = wp_json_encode( self::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === file_put_contents( $path, $json ) ) {
			throw new \RuntimeException( 'Unable to write ' . self::FILE );
		}
		return $path;
	}

	/**
	 * Read manifest.json from a directory (or a path to it).
	 *
	 * @param string $dir_or_file Directory or file.
	 * @return array|null Manifest, or null when absent/invalid.
	 */
	public static function read( $dir_or_file ) {
		$path = is_dir( $dir_or_file ) ? rtrim( $dir_or_file, '/\\' ) . '/' . self::FILE : $dir_or_file;
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $data ) || ! isset( $data['source_prefix'] ) || ! preg_match( '/^[A-Za-z0-9_$]*$/', (string) $data['source_prefix'] ) ) {
			return null;
		}
		return $data;
	}
}
