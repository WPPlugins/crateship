<?php

namespace Crateship\Controllers\Ajax;

use Crateship\Services\Import\ImportManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ImportController {

	private $plugin;

	public function __construct( $plugin ) {
		$this->plugin = $plugin;

		add_action(
			'wp_ajax_crateship_start_import',
			array( $this, 'handle_start_import' )
		);

		add_action(
			'wp_ajax_crateship_get_import_progress',
			array( $this, 'handle_get_import_progress' )
		);

		add_action(
			'wp_ajax_crateship_cancel_import',
			array( $this, 'handle_cancel_import' )
		);
	}

	public function handle_start_import() {

		check_ajax_referer(
			'crateship_import_nonce',
			'nonce'
		);

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'message' => 'Permission denied'
				)
			);
		}

		if ( empty( $_FILES['migration_file'] ) ) {
			wp_send_json_error(
				array(
					'message' => 'No archive uploaded'
				)
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$uploaded = wp_handle_upload(
			$_FILES['migration_file'],
			array(
				'test_form' => false
			)
		);

		if ( isset( $uploaded['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $uploaded['error']
				)
			);
		}

		try {

			$manager = new ImportManager();

			$result = $manager->import(
				$uploaded['file'],
				array(
					'overwrite' => true
				)
			);

			wp_send_json_success( $result );

		} catch ( \Exception $e ) {

			wp_send_json_error(
				array(
					'message' => $e->getMessage()
				)
			);

		}

	}

	public function handle_get_import_progress() {

		wp_send_json_success();

	}

	public function handle_cancel_import() {

		wp_send_json_success();

	}

}