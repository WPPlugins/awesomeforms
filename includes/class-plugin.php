<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms;

defined( 'ABSPATH' ) || exit;

class Plugin {

	/**
	 * @var Plugin|null
	 */
	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function boot(): void {
		add_action( 'init', array( $this, 'init' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		Admin::register();
		Responses::register();
		Notifier::register();
		Migration\Admin_Page::register();
		do_action( 'awesomeforms_loaded' );
	}

	public function init(): void {
		Embed::register();
		wp_set_script_translations( 'awesomeforms-form-editor-script', 'awesomeforms' );
	}
}
