<?php
/**
 * REST routes the block editor and the admin screens call.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms;

defined( 'ABSPATH' ) || exit;

class Rest {

	const NAMESPACE_V1 = 'awesomeforms/v1';

	public static function register(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/forms',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'forms' ),
				'permission_callback' => function (): bool {
					return current_user_can( 'edit_posts' );
				},
			)
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function forms() {
		if ( ! Connection::is_connected() ) {
			return new \WP_Error( 'awesomeforms_disconnected', __( 'Connect this site to AwesomeFor.ms first, from the AwesomeFor.ms menu.', 'awesomeforms' ), array( 'status' => 409 ) );
		}

		$forms = Api_Client::forms();

		if ( is_wp_error( $forms ) ) {
			return new \WP_Error( $forms->get_error_code(), $forms->get_error_message(), array( 'status' => 502 ) );
		}

		return rest_ensure_response(
			array(
				'forms' => array_map(
					function ( array $form ): array {
						return array(
							'uuid'   => Cast::string( $form['uuid'] ?? '' ),
							'title'  => Cast::string( $form['title'] ?? '' ),
							'status' => Cast::string( $form['status'] ?? '' ),
						);
					},
					$forms
				),
				'popup' => Api_Client::has_feature( 'embed_sdk' ),
			)
		);
	}
}
