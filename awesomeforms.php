<?php
/**
 * Plugin Name:       AwesomeFor.ms
 * Description:       Embed your AwesomeFor.ms forms in WordPress, manage them from the admin, and import your forms and responses from Formidable, Gravity Forms, WPForms, Elementor Pro or Contact Form 7.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            AwesomeFor.ms
 * Author URI:        https://awesomefor.ms
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       awesomeforms
 *
 * @package AwesomeForms
 */

defined( 'ABSPATH' ) || exit;

define( 'AWESOMEFORMS_VERSION', '1.0.0' );
define( 'AWESOMEFORMS_FILE', __FILE__ );
define( 'AWESOMEFORMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'AWESOMEFORMS_URL', plugin_dir_url( __FILE__ ) );

if ( ! defined( 'AWESOMEFORMS_SERVICE_URL' ) ) {
	define( 'AWESOMEFORMS_SERVICE_URL', 'https://awesomefor.ms' );
}

require_once AWESOMEFORMS_DIR . 'includes/class-cast.php';
require_once AWESOMEFORMS_DIR . 'includes/class-secret.php';
require_once AWESOMEFORMS_DIR . 'includes/class-connection.php';
require_once AWESOMEFORMS_DIR . 'includes/class-api-client.php';
require_once AWESOMEFORMS_DIR . 'includes/class-embed.php';
require_once AWESOMEFORMS_DIR . 'includes/class-rest.php';
require_once AWESOMEFORMS_DIR . 'includes/class-admin.php';
require_once AWESOMEFORMS_DIR . 'includes/class-responses.php';
require_once AWESOMEFORMS_DIR . 'includes/class-notifier.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/interface-source.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-formidable-source.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-gravity-forms-source.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-wpforms-source.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/interface-post-scoped.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-elementor-source.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-contact-form-7-template.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-contact-form-7-markup.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-contact-form-7-flamingo.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-contact-form-7-cfdb7.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-contact-form-7-source.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-sources.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-migration.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-admin-page.php';
require_once AWESOMEFORMS_DIR . 'includes/migration/class-switchover.php';
require_once AWESOMEFORMS_DIR . 'includes/class-plugin.php';

register_deactivation_hook( __FILE__, array( AwesomeForms\Notifier::class, 'forget' ) );
AwesomeForms\Plugin::instance()->boot();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once AWESOMEFORMS_DIR . 'includes/migration/class-cli.php';
	\WP_CLI::add_command( 'awesomeforms', \AwesomeForms\Migration\Cli::class );
}
