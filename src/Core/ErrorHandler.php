<?php
/**
 * ErrorHandler
 *
 * Centralized error handling and exception management.
 *
 * @package Crateship\Core
 */

namespace Crateship\Core;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ErrorHandler Class
 */
class ErrorHandler {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Whether error handler is registered.
	 *
	 * @var bool
	 */
	private $registered = false;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register error handlers.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		set_error_handler( array( $this, 'handle_error' ) );
		set_exception_handler( array( $this, 'handle_exception' ) );
		register_shutdown_function( array( $this, 'handle_shutdown' ) );

		$this->registered = true;
	}

	/**
	 * Unregister error handlers.
	 *
	 * @return void
	 */
	public function unregister() {
		if ( ! $this->registered ) {
			return;
		}

		restore_error_handler();
		restore_exception_handler();

		$this->registered = false;
	}

	/**
	 * Handle PHP error.
	 *
	 * @param int    $errno Error number.
	 * @param string $errstr Error message.
	 * @param string $errfile Error file.
	 * @param int    $errline Error line.
	 * @return bool
	 */
	public function handle_error( $errno, $errstr, $errfile, $errline ) {
		// Don't handle suppressed errors.
		if ( ! ( error_reporting() & $errno ) ) {
			return false;
		}

		$error_types = array(
			E_ERROR             => 'Error',
			E_WARNING           => 'Warning',
			E_PARSE             => 'Parse Error',
			E_NOTICE            => 'Notice',
			E_CORE_ERROR        => 'Core Error',
			E_CORE_WARNING      => 'Core Warning',
			E_COMPILE_ERROR     => 'Compile Error',
			E_COMPILE_WARNING   => 'Compile Warning',
			E_USER_ERROR        => 'User Error',
			E_USER_WARNING      => 'User Warning',
			E_USER_NOTICE       => 'User Notice',
			E_RECOVERABLE_ERROR => 'Recoverable Error',
			E_DEPRECATED        => 'Deprecated',
			E_USER_DEPRECATED   => 'User Deprecated',
		);

		// E_STRICT (2048) is deprecated as a constant in PHP 8.4; use its literal value.
		$error_types[2048] = 'Strict Notice';

		$error_type = isset( $error_types[ $errno ] ) ? $error_types[ $errno ] : 'Unknown Error';

		$message = sprintf(
			'%s: %s in %s on line %d',
			$error_type,
			$errstr,
			$errfile,
			$errline
		);

		$this->log_error( $message );

		// Don't execute PHP internal error handler.
		return true;
	}

	/**
	 * Handle uncaught exception.
	 *
	 * @param \Throwable $exception The exception.
	 * @return void
	 */
	public function handle_exception( $exception ) {
		$message = sprintf(
			'Uncaught Exception: %s in %s on line %d',
			$exception->getMessage(),
			$exception->getFile(),
			$exception->getLine()
		);

		$this->log_error( $message );
		$this->log_error( $exception->getTraceAsString() );

		// Show user-friendly error in admin.
		if ( is_admin() && current_user_can( CRATESHIP_CAPABILITY ) ) {
			add_action( 'admin_notices', function() use ( $exception ) {
				$this->display_admin_error( $exception );
			} );
		}
	}

	/**
	 * Handle fatal error on shutdown.
	 *
	 * @return void
	 */
	public function handle_shutdown() {
		$error = error_get_last();

		if ( null === $error ) {
			return;
		}

		// Only handle fatal errors.
		if ( ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			return;
		}

		$message = sprintf(
			'Fatal Error: %s in %s on line %d',
			$error['message'],
			$error['file'],
			$error['line']
		);

		$this->log_error( $message );
	}

	/**
	 * Log error message.
	 *
	 * @param string $message Error message.
	 * @return void
	 */
	private function log_error( $message ) {
		if ( function_exists( 'error_log' ) ) {
			crateship_debug_log( '[Crateship] ' . $message );
		}
	}

	/**
	 * Display admin error notice.
	 *
	 * @param \Throwable $exception The exception.
	 * @return void
	 */
	private function display_admin_error( $exception ) {
		$message = sprintf(
			/* translators: %s: Error message */
			esc_html__( 'Crateship Error: %s', 'crateship' ),
			esc_html( $exception->getMessage() )
		);

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			wp_kses_post( $message )
		);
	}

	/**
	 * Convert exception to user-friendly message.
	 *
	 * @param \Throwable $exception The exception.
	 * @return string
	 */
	public function get_user_message( $exception ) {
		// Check if it's a plugin-specific exception.
		if ( $exception instanceof \Crateship\Exceptions\MigrationException ) {
			return $exception->getMessage();
		}

		// Generic error message for production.
		if ( ! $this->is_debug_mode() ) {
			return esc_html__( 'An error occurred during the migration process. Please check the error logs for details.', 'crateship' );
		}

		// Detailed message for debug mode.
		return sprintf(
			'%s: %s',
			get_class( $exception ),
			$exception->getMessage()
		);
	}

	/**
	 * Check if debug mode is enabled.
	 *
	 * @return bool
	 */
	private function is_debug_mode() {
		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/**
	 * Get the plugin instance.
	 *
	 * @return Plugin
	 */
	public function get_plugin() {
		return $this->plugin;
	}
}
