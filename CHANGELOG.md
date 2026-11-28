# Changelog

All notable changes to Crateship will be documented in this file.

## [1.0.0] - 2026-10-20

### Added
- Table-prefix rewrite, manifest.json, serialization-safe URL replacement, destination backup before import.
- Server-sized upload chunks with automatic retries.

### Changed
- Renamed to Crateship; data folder moved to uploads/crateship; debug logging only with WP_DEBUG_LOG.
- Restore refuses package paths that leave their folder and symlinked source files.
- Export contains only this site's tables and plugins/themes/uploads (no WordPress core).

### Fixed
- Newlines and spacing inside imported text were collapsed.
- PHP 8.4/8.5 deprecations; PHP 7.4 platform check.

## [1.0.0-rc1] - 2026-07-27

### Added
- Chunked resumable exports for large websites
- Large file manifest support (200,000+ files)
- Resumable database export with row chunking
- Resumable archive creation with ZIP append support
- Export cancellation with proper cleanup
- Session locking to prevent concurrent exports
- Performance logging and monitoring
- Weighted progress calculation across export phases
- Configurable chunk sizes for different environments
- Export system health check endpoint
- Diagnostic mode for troubleshooting

### Changed
- Replaced transient file list storage with manifest file on disk
- Refactored export architecture into dedicated service classes
- Improved error handling and recovery support
- Enhanced security with nonce verification and capability checks

### Fixed
- Memory issues with large file exports
- Timeout issues with large database exports
- State preservation for resume after interruption
- ZIP archive corruption on resume

### Security
- Added nonce verification to all AJAX endpoints
- Implemented capability checks for export operations
- Added session isolation for export operations
- Path traversal prevention in file operations

## [Unreleased]
