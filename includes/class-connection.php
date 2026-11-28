<?php
/**
 * Link between this WordPress site and an AwesomeFor.ms account.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the OAuth client and tokens, and runs the authorization code flow with PKCE.
 */
class Connection {

	const OPTION        = 'awesomeforms_connection';
	const STATE_PREFIX  = 'awesomeforms_oauth_';
	const SCOPES        = 'forms:read forms:write responses:read imports:write';
	const CALLBACK_PAGE = 'awesomeforms';

	/**
	 * Public address of the service, as the browser reaches it.
	 */
	public static function service_url(): string {
		return untrailingslashit( Cast::string( apply_filters( 'awesomeforms_service_url', AWESOMEFORMS_SERVICE_URL ) ) );
	}

	/**
	 * Address the WordPress server uses to call the API; differs only in local setups.
	 */
	public static function api_base_url(): string {
		$internal = defined( 'AWESOMEFORMS_SERVICE_INTERNAL_URL' ) ? AWESOMEFORMS_SERVICE_INTERNAL_URL : self::service_url();

		return untrailingslashit( (string) $internal );
	}

	public static function public_url( string $url ): string {
		$internal = self::api_base_url();

		return 0 === strpos( $url, $internal ) ? self::service_url() . substr( $url, strlen( $internal ) ) : $url;
	}

	public static function redirect_uri(): string {
		return admin_url( 'admin.php?page=' . self::CALLBACK_PAGE );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		$stored = get_option( self::OPTION, array() );

		return Cast::map( $stored );
	}

	/**
	 * @phpstan-impure
	 */
	public static function is_connected(): bool {
		$data = self::data();

		return ! empty( $data['access_token'] ) || ! empty( $data['personal_token'] );
	}

	/**
	 * @param array<string, mixed> $changes Values to merge into the stored connection.
	 */
	public static function update( array $changes ): void {
		update_option( self::OPTION, array_merge( self::data(), $changes ), false );
	}

	public static function forget(): void {
		$client_id = Cast::string( self::data()['client_id'] ?? '' );
		delete_option( self::OPTION );

		if ( '' !== $client_id ) {
			update_option( self::OPTION, array( 'client_id' => $client_id ), false );
		}
	}

	/**
	 * Registers the OAuth client of this site once, then returns its id.
	 *
	 * @return string|\WP_Error
	 */
	public static function client_id() {
		$data = self::data();

		if ( ! empty( $data['client_id'] ) && ( $data['client_redirect'] ?? '' ) === self::redirect_uri() ) {
			return Cast::string( $data['client_id'] );
		}

		$response = wp_remote_post(
			self::api_base_url() . '/api/v1/wordpress/clients',
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'body'    => Cast::string(
					wp_json_encode(
						array(
							'site_url'     => home_url(),
							'redirect_uri' => self::redirect_uri(),
						)
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body      = Cast::map( json_decode( Cast::string( wp_remote_retrieve_body( $response ) ), true ) );
		$client_id = Cast::string( $body['client_id'] ?? '' );

		if ( 201 !== wp_remote_retrieve_response_code( $response ) || '' === $client_id ) {
			$message = isset( $body['error_description'] ) ? Cast::string( $body['error_description'] ) : __( 'AwesomeFor.ms refused to register this site.', 'awesomeforms' );

			return new \WP_Error( 'awesomeforms_register', $message );
		}

		self::update(
			array(
				'client_id'       => $client_id,
				'client_redirect' => self::redirect_uri(),
			)
		);

		return $client_id;
	}

	/**
	 * Address of the consent screen; the verifier waits in a transient keyed by the state.
	 *
	 * @return string|\WP_Error
	 */
	public static function authorization_url() {
		$client_id = self::client_id();

		if ( is_wp_error( $client_id ) ) {
			return $client_id;
		}

		$verifier = self::random( 64 );
		$state    = self::random( 32 );

		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'verifier' => $verifier,
				'user'     => get_current_user_id(),
			),
			15 * MINUTE_IN_SECONDS
		);

		return self::service_url() . '/oauth/authorize?' . http_build_query(
			array(
				'response_type'         => 'code',
				'client_id'             => $client_id,
				'redirect_uri'          => self::redirect_uri(),
				'scope'                 => self::SCOPES,
				'state'                 => $state,
				'code_challenge'        => self::challenge( $verifier ),
				'code_challenge_method' => 'S256',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Exchanges the code sent back by the consent screen.
	 *
	 * @return true|\WP_Error
	 */
	public static function complete( string $state, string $code ) {
		$pending = get_transient( self::STATE_PREFIX . $state );
		delete_transient( self::STATE_PREFIX . $state );

		if ( ! is_array( $pending ) || Cast::int( $pending['user'] ?? 0 ) !== get_current_user_id() ) {
			return new \WP_Error( 'awesomeforms_state', __( 'This connection link has expired. Start again.', 'awesomeforms' ) );
		}

		return self::token_request(
			array(
				'grant_type'    => 'authorization_code',
				'client_id'     => Cast::string( self::data()['client_id'] ?? '' ),
				'redirect_uri'  => self::redirect_uri(),
				'code_verifier' => Cast::string( $pending['verifier'] ?? '' ),
				'code'          => $code,
			)
		);
	}

	/**
	 * A valid access token, refreshed when it is about to expire.
	 *
	 * @return string|\WP_Error
	 */
	public static function access_token() {
		$data = self::data();

		if ( ! empty( $data['personal_token'] ) ) {
			return Secret::open( Cast::string( $data['personal_token'] ) );
		}

		if ( empty( $data['access_token'] ) ) {
			return new \WP_Error( 'awesomeforms_disconnected', __( 'This site is not connected to AwesomeFor.ms.', 'awesomeforms' ) );
		}

		if ( Cast::int( $data['expires_at'] ?? 0 ) > time() + 60 ) {
			return Secret::open( Cast::string( $data['access_token'] ) );
		}

		$refreshed = self::token_request(
			array(
				'grant_type'    => 'refresh_token',
				'client_id'     => Cast::string( $data['client_id'] ?? '' ),
				'refresh_token' => Secret::open( Cast::string( $data['refresh_token'] ?? '' ) ),
				'scope'         => self::SCOPES,
			)
		);

		if ( is_wp_error( $refreshed ) ) {
			self::forget();

			return $refreshed;
		}

		return Secret::open( Cast::string( self::data()['access_token'] ?? '' ) );
	}

	/**
	 * @param array<string, string> $params Form parameters of the token request.
	 * @return true|\WP_Error
	 */
	private static function token_request( array $params ) {
		$response = wp_remote_post(
			self::api_base_url() . '/oauth/token',
			array(
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = Cast::map( json_decode( Cast::string( wp_remote_retrieve_body( $response ) ), true ) );

		if ( 200 !== wp_remote_retrieve_response_code( $response ) || empty( $body['access_token'] ) ) {
			return new \WP_Error( 'awesomeforms_token', __( 'AwesomeFor.ms did not accept the connection. Start again.', 'awesomeforms' ) );
		}

		self::update(
			array(
				'access_token'  => Secret::seal( Cast::string( $body['access_token'] ) ),
				'refresh_token' => Secret::seal( Cast::string( $body['refresh_token'] ?? '' ) ),
				'expires_at'    => time() + Cast::int( $body['expires_in'] ?? 3600 ),
				'connected_at'  => self::data()['connected_at'] ?? time(),
			)
		);

		return true;
	}

	/**
	 * Personal token pasted by hand, for sites the service cannot redirect back to.
	 */
	public static function use_personal_token( string $token ): void {
		self::update(
			array(
				'personal_token' => Secret::seal( $token ),
				'connected_at'   => time(),
			)
		);
	}

	public static function challenge( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	private static function random( int $length ): string {
		return substr( rtrim( strtr( base64_encode( random_bytes( max( 1, $length ) ) ), '+/', '-_' ), '=' ), 0, $length ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
