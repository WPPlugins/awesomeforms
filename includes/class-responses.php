<?php
/**
 * Responses screen and dashboard widget. Responses are read live from AwesomeFor.ms on
 * every view and never stored in WordPress.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms;

defined( 'ABSPATH' ) || exit;

class Responses {

	const SLUG = 'awesomeforms-responses';

	const PER_PAGE = 25;

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 15 );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ) );
	}

	public static function menu(): void {
		add_submenu_page(
			Connection::CALLBACK_PAGE,
			__( 'Responses', 'awesomeforms' ),
			__( 'Responses', 'awesomeforms' ),
			Admin::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function url( int $form = 0, int $page = 1 ): string {
		return add_query_arg(
			array_filter(
				array(
					'page'  => self::SLUG,
					'form'  => 0 !== $form ? $form : null,
					'paged' => $page > 1 ? $page : null,
				)
			),
			admin_url( 'admin.php' )
		);
	}

	public static function render(): void {
		echo '<div class="wrap awesomeforms-admin">';
		echo '<h1>' . esc_html__( 'Responses', 'awesomeforms' ) . '</h1>';

		if ( ! Connection::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect this site to AwesomeFor.ms first, from the AwesomeFor.ms menu.', 'awesomeforms' ) . '</p></div>';

			return;
		}

		$forms = Api_Client::forms();
		if ( is_wp_error( $forms ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $forms->get_error_message() ) . '</p></div></div>';

			return;
		}

		if ( ! $forms ) {
			echo '<p>' . esc_html__( 'No form yet.', 'awesomeforms' ) . '</p></div>';

			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$current = isset( $_GET['form'] ) && is_string( $_GET['form'] ) ? absint( sanitize_text_field( wp_unslash( $_GET['form'] ) ) ) : Cast::int( $forms[0]['id'] ?? 0 );
		$page    = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( sanitize_text_field( wp_unslash( $_GET['paged'] ) ) ) ) : 1;
		// phpcs:enable

		self::render_picker( $forms, $current );

		$form = null;
		foreach ( $forms as $candidate ) {
			if ( Cast::int( $candidate['id'] ?? 0 ) === $current ) {
				$form = $candidate;
			}
		}

		if ( null === $form ) {
			echo '</div>';

			return;
		}

		$result = Api_Client::request(
			'GET',
			'forms/' . $current . '/responses?' . http_build_query(
				array(
					'page'     => $page,
					'per_page' => self::PER_PAGE,
				)
			)
		);
		if ( is_wp_error( $result ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $result->get_error_message() ) . '</p></div></div>';

			return;
		}

		self::render_table( $form, $result, $page );
		echo '</div>';
	}

	/**
	 * @param list<array<string, mixed>> $forms
	 */
	private static function render_picker( array $forms, int $current ): void {
		echo '<form method="get" class="awesomeforms-picker">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label for="awesomeforms-form">' . esc_html__( 'Form', 'awesomeforms' ) . '</label> ';
		echo '<select id="awesomeforms-form" name="form" data-testid="awesomeforms-responses-form">';
		foreach ( $forms as $form ) {
			printf(
				'<option value="%1$d"%2$s>%3$s (%4$s)</option>',
				absint( Cast::int( $form['id'] ?? 0 ) ),
				selected( Cast::int( $form['id'] ?? 0 ), $current, false ),
				esc_html( Cast::string( $form['title'] ?? '' ) ),
				esc_html( number_format_i18n( Cast::int( $form['responses'] ?? 0 ) ) )
			);
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Show', 'awesomeforms' ) . '</button>';
		echo '</form>';
	}

	/**
	 * @param array<string, mixed> $form
	 * @param array<string, mixed> $result
	 */
	private static function render_table( array $form, array $result, int $page ): void {
		$columns   = array_slice( Cast::rows( $result['columns'] ?? array() ), 0, 6 );
		$responses = Cast::rows( $result['responses'] ?? array() );
		$online    = (string) preg_replace( '#/edit$#', '/responses', Connection::public_url( Cast::string( $form['edit_url'] ?? '' ) ) );
		$total     = Cast::int( $result['total'] ?? 0 );
		$form_id   = Cast::int( $form['id'] ?? 0 );

		printf(
			'<p>%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a></p>',
			/* translators: %s: number of responses. */
			esc_html( sprintf( _n( '%s response.', '%s responses.', $total, 'awesomeforms' ), number_format_i18n( $total ) ) ),
			esc_url( $online ),
			esc_html__( 'See every column and export them on AwesomeFor.ms', 'awesomeforms' )
		);

		if ( ! $responses ) {
			echo '<p>' . esc_html__( 'No response yet.', 'awesomeforms' ) . '</p>';

			return;
		}

		echo '<table class="widefat striped awesomeforms-responses" data-testid="awesomeforms-responses"><thead><tr><th scope="col">' . esc_html__( 'Received', 'awesomeforms' ) . '</th>';
		foreach ( $columns as $column ) {
			echo '<th scope="col">' . esc_html( Cast::string( $column['label'] ?? '' ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $responses as $response ) {
			echo '<tr>';
			printf(
				'<td><a href="%1$s" target="_blank" rel="noopener">%2$s</a></td>',
				esc_url( $online . '/' . Cast::int( $response['id'] ?? 0 ) ),
				esc_html( Cast::string( wp_date( Cast::string( get_option( 'date_format' ) ) . ' ' . Cast::string( get_option( 'time_format' ) ), Cast::int( strtotime( Cast::string( $response['submitted_at'] ?? '' ) ) ) ) ) )
			);
			foreach ( $columns as $column ) {
				$value = $response[ Cast::string( $column['key'] ?? '' ) ] ?? '';
				echo '<td>' . esc_html( wp_trim_words( Cast::string( $value ), 20 ) ) . '</td>';
			}
			echo '</tr>';
		}

		echo '</tbody></table>';

		echo '<p class="awesomeforms-pages">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( $form_id, $page - 1 ) ) . '">' . esc_html__( 'Newer', 'awesomeforms' ) . '</a> ';
		}
		if ( ! empty( $result['next_page'] ) ) {
			echo '<a class="button" href="' . esc_url( self::url( $form_id, $page + 1 ) ) . '" data-testid="awesomeforms-responses-older">' . esc_html__( 'Older', 'awesomeforms' ) . '</a>';
		}
		echo '</p>';
	}

	public static function dashboard(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) || ! Connection::is_connected() ) {
			return;
		}

		wp_add_dashboard_widget( 'awesomeforms_responses', 'AwesomeFor.ms', array( __CLASS__, 'render_widget' ) );
	}

	public static function render_widget(): void {
		$forms = Api_Client::forms();

		if ( is_wp_error( $forms ) ) {
			echo '<p>' . esc_html( $forms->get_error_message() ) . '</p>';

			return;
		}

		usort(
			$forms,
			function ( array $a, array $b ): int {
				return strcmp( Cast::string( $b['updated_at'] ?? '' ), Cast::string( $a['updated_at'] ?? '' ) );
			}
		);

		echo '<ul class="awesomeforms-widget" data-testid="awesomeforms-widget">';
		foreach ( array_slice( $forms, 0, 5 ) as $form ) {
			printf(
				'<li><a href="%1$s">%2$s</a> <span class="count">%3$s</span></li>',
				esc_url( self::url( Cast::int( $form['id'] ?? 0 ) ) ),
				esc_html( Cast::string( $form['title'] ?? '' ) ),
				/* translators: %s: number of responses. */
				esc_html( sprintf( _n( '%s response', '%s responses', Cast::int( $form['responses'] ?? 0 ), 'awesomeforms' ), number_format_i18n( Cast::int( $form['responses'] ?? 0 ) ) ) )
			);
		}
		echo '</ul>';

		if ( ! $forms ) {
			echo '<p>' . esc_html__( 'No form yet.', 'awesomeforms' ) . '</p>';
		}
	}
}
