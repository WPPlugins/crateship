<?php
/**
 * AdminMenu
 *
 * Admin menu registration.
 *
 * @package Crateship\Admin
 */

namespace Crateship\Admin;

use Crateship\Core\Plugin;
use Crateship\Controllers\Admin\SettingsController;
use Crateship\Controllers\Admin\DashboardController;
use Crateship\Controllers\Ajax\UploadManager;
use Crateship\Controllers\Ajax\DownloadController;
use Crateship\Controllers\Ajax\ChunkUploadController;
use Crateship\Controllers\Ajax\ProgressController;
use Crateship\Controllers\Ajax\RestoreController;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AdminMenu Class
 */
class AdminMenu {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Settings controller.
	 *
	 * @var SettingsController
	 */
	private $settings_controller;

	/**
	 * Dashboard controller.
	 *
	 * @var DashboardController
	 */
	private $dashboard_controller;

	/**
	 * Upload manager.
	 *
	 * @var UploadManager
	 */
	private $upload_manager;

	/**
	 * Download controller.
	 *
	 * @var DownloadController
	 */
	private $download_controller;

	/**
	 * Chunk upload controller.
	 *
	 * @var ChunkUploadController
	 */
	private $chunk_upload_controller;

	/**
	 * Progress controller.
	 *
	 * @var ProgressController
	 */
	private $progress_controller;

	/**
	 * Restore controller.
	 *
	 * @var RestoreController
	 */
	private $restore_controller;

	/**
	 * Menu slug.
	 *
	 * @var string
	 */
	private $menu_slug = 'crateship';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->settings_controller = new SettingsController( $plugin );
		$this->dashboard_controller = new DashboardController( $plugin );
		$this->upload_manager = new UploadManager( $plugin );
		$this->download_controller = new DownloadController( $plugin );
		$this->chunk_upload_controller = new ChunkUploadController( $plugin );
		$this->progress_controller = new ProgressController( $plugin );
		$this->restore_controller = new RestoreController( $plugin );
	}

	/**
	 * Register admin menu.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_menu', array( $this, 'add_submenus' ) );
	}

	/**
	 * Boot the admin menu.
	 *
	 * @return void
	 */
	public function boot() {
		$this->settings_controller->init();
		$this->dashboard_controller->init();
		$this->upload_manager->init();
		$this->download_controller->init();
		$this->chunk_upload_controller->init();
		$this->progress_controller->init();
		$this->restore_controller->init();
	}

	/**
	 * Add main menu.
	 *
	 * @return void
	 */
	public function add_menu() {
		$menu_position = crateship_get_option( 'admin_menu_position', 30 );

		add_menu_page(
			esc_html__( 'Crateship', 'crateship' ),
			esc_html__( 'Crateship', 'crateship' ),
			CRATESHIP_CAPABILITY,
			$this->menu_slug,
			array( $this, 'render_dashboard' ),
			'dashicons-migrate',
			$menu_position
		);
	}

	/**
	 * Add submenus.
	 *
	 * @return void
	 */
	public function add_submenus() {
		// Dashboard submenu (default).
		add_submenu_page(
			$this->menu_slug,
			esc_html__( 'Dashboard', 'crateship' ),
			esc_html__( 'Dashboard', 'crateship' ),
			CRATESHIP_CAPABILITY,
			$this->menu_slug,
			array( $this, 'render_dashboard' )
		);

		// Export submenu.
		add_submenu_page(
			$this->menu_slug,
			esc_html__( 'Export', 'crateship' ),
			esc_html__( 'Export', 'crateship' ),
			CRATESHIP_CAPABILITY,
			$this->menu_slug . '-export',
			array( $this, 'render_export' )
		);

		// Import submenu.
		add_submenu_page(
			$this->menu_slug,
			esc_html__( 'Import', 'crateship' ),
			esc_html__( 'Import', 'crateship' ),
			CRATESHIP_CAPABILITY,
			$this->menu_slug . '-import',
			array( $this, 'render_import' )
		);

		// Settings submenu.
		add_submenu_page(
			$this->menu_slug,
			esc_html__( 'Settings', 'crateship' ),
			esc_html__( 'Settings', 'crateship' ),
			CRATESHIP_CAPABILITY,
			$this->menu_slug . '-settings',
			array( $this, 'render_settings' )
		);

		// Logs submenu.
		add_submenu_page(
			$this->menu_slug,
			esc_html__( 'Logs', 'crateship' ),
			esc_html__( 'Logs', 'crateship' ),
			CRATESHIP_CAPABILITY,
			$this->menu_slug . '-logs',
			array( $this, 'render_logs' )
		);
	}

	/**
	 * Render dashboard page.
	 *
	 * @return void
	 */
	public function render_dashboard() {
		$this->load_template( 'dashboard', array( 'controller' => $this->dashboard_controller ) );
	}

	/**
	 * Render export page.
	 *
	 * @return void
	 */
	public function render_export() {
		$this->load_template( 'export' );
	}

	/**
	 * Render import page.
	 *
	 * @return void
	 */
	public function render_import() {
		$this->load_template( 'import' );
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */
	public function render_settings() {
		$view_args = array(
			'controller' => $this->settings_controller,
		);
		$this->load_template( 'settings', $view_args );
	}

	/**
	 * Render logs page.
	 *
	 * @return void
	 */
	public function render_logs() {
		$this->load_template( 'logs' );
	}

	/**
	 * Load template.
	 *
	 * @param string $template Template name.
	 * @param array  $view_args View arguments.
	 * @return void
	 */
	private function load_template( $template, $view_args = array() ) {
		$template_file = CRATESHIP_VIEWS_DIR . 'Admin/' . $template . '.php';

		if ( file_exists( $template_file ) ) {
			extract( $view_args, EXTR_SKIP );
			require $template_file;
		} else {
			printf(
				'<div class="wrap"><h1>%s</h1><p>%s</p></div>',
				esc_html__( 'Template Not Found', 'crateship' ),
				esc_html__( 'The requested template could not be found.', 'crateship' )
			);
		}
	}

	/**
	 * Get menu slug.
	 *
	 * @return string
	 */
	public function get_menu_slug() {
		return $this->menu_slug;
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
