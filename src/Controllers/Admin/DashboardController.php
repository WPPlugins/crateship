<?php
/**
 * DashboardController
 *
 * Supplies the dashboard page with real plugin-status and recent-activity
 * data. src/Views/Admin/dashboard.php has always expected an instance of
 * this class (via $view_args['controller']), but it never existed — the
 * page silently rendered with an always-null controller, which is why
 * "Recent Activity" only ever showed "No recent activity."
 *
 * @package Crateship\Controllers\Admin
 */

namespace Crateship\Controllers\Admin;

use Crateship\Core\Plugin;
use Crateship\Services\Logging\ActivityLog;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DashboardController Class
 */
class DashboardController {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Get overall plugin status, including system requirement checks.
	 *
	 * @return array
	 */
	public function get_plugin_status() {
		$requirements = function_exists( 'crateship_check_requirements' )
			? crateship_check_requirements()
			: array();

		$all_passed = true;
		foreach ( $requirements as $requirement ) {
			if ( empty( $requirement['passed'] ) ) {
				$all_passed = false;
				break;
			}
		}

		$status = array(
			'status'      => $all_passed ? 'active' : 'inactive',
			'label'       => $all_passed
				? __( 'Active', 'crateship' )
				: __( 'Requirements Not Met', 'crateship' ),
			'description' => $all_passed
				? __( 'Plugin is running normally', 'crateship' )
				: __( 'One or more system requirements are not met — see below', 'crateship' ),
		);

		// Merge in the individual requirement checks (php_version, wp_version)
		// so the view's requirements-list section can read them directly.
		return array_merge( $status, $requirements );
	}

	/**
	 * Get the most recent migration (export or import) plus a short recent
	 * activity list, for the dashboard's status card and activity table.
	 *
	 * @return array
	 */
	public function get_last_migration() {
		$latest = ActivityLog::get_latest();
		$all    = ActivityLog::get_all();


		if ( ! $latest ) {
			return array(
				'status' => 'none',
				'label'  => __( 'No migrations yet', 'crateship' ),
			);
		}

		return array(
			'status'   => $latest['status'],
			'label'    => sprintf(
				/* translators: 1: run type (Export/Import), 2: status label. */
				__( '%1$s %2$s', 'crateship' ),
				$latest['type_label'],
				$latest['status_label']
			),
			'date'     => $latest['date'],
			'activity' => $all,
		);
	}

	/**
	 * Register AJAX hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action(
			'wp_ajax_crateship_get_dashboard_data',
			array( $this, 'handle_get_dashboard_data' )
		);
	}

	/**
	 * AJAX handler: return current plugin status and recent activity as
	 * JSON, for the dashboard page to fetch live via JavaScript.
	 *
	 * This exists as a deliberate alternative to rendering this data
	 * directly into the page's initial server-rendered HTML. A dedicated
	 * AJAX request is far less likely to be served from any full-page
	 * cache a hosting environment might have in front of PHP — every
	 * response here is marked explicitly non-cacheable, and the request
	 * itself only fires after the page has already loaded, at a URL the
	 * browser has never cached a matching response for.
	 *
	 * @return void
	 */
	public function handle_get_dashboard_data() {
		check_ajax_referer( 'crateship_dashboard', 'nonce' );

		if ( ! current_user_can( CRATESHIP_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'crateship' ) ) );
		}

		nocache_headers();

		wp_send_json_success(
			array(
				'plugin_status'  => $this->get_plugin_status(),
				'last_migration' => $this->get_last_migration(),
			)
		);
	}

	/**
	 * Get plugin instance.
	 *
	 * @return Plugin
	 */
	public function get_plugin() {
		return $this->plugin;
	}
}
