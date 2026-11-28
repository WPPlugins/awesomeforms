<?php
/**
 * Removes the plugin's options when it is deleted from the Plugins screen.
 *
 * @package AwesomeForms
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The switchover backups (post meta) are kept: they hold the original content of the pages.
delete_option( 'awesomeforms_connection' );
delete_option( 'awesomeforms_migration' );
delete_option( 'awesomeforms_response_cursors' );
delete_transient( 'awesomeforms_account' );
wp_clear_scheduled_hook( 'awesomeforms_poll_responses' );
