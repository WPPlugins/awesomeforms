<?php
/**
 * Fires awesomeforms_new_response for each new response, so themes and plugins can react.
 * Checks AwesomeFor.ms every five minutes and only keeps the last response id seen per form.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms;

defined( 'ABSPATH' ) || exit;

class Notifier {

	const HOOK = 'awesomeforms_new_response';

	const EVENT = 'awesomeforms_poll_responses';

	const CURSORS = 'awesomeforms_response_cursors';

	const FEATURE = 'webhooks';

	const PER_PAGE = 50;

	public static function register(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- five minutes is the intended pace.
		add_action(
			self::EVENT,
			function (): void {
				self::poll();
			}
		);
		add_action( 'init', array( __CLASS__, 'plan' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $schedules
	 * @return array<string, array<string, mixed>>
	 */
	public static function schedule( array $schedules ): array {
		$schedules['awesomeforms_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes', 'awesomeforms' ),
		);

		return $schedules;
	}

	public static function plan(): void {
		$wanted = Connection::is_connected() && has_action( self::HOOK );
		$next   = wp_next_scheduled( self::EVENT );

		if ( $wanted && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'awesomeforms_five_minutes', self::EVENT );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( self::EVENT );
		}
	}

	/**
	 * @return int Number of responses announced.
	 */
	public static function poll(): int {
		if ( ! has_action( self::HOOK ) || ! Api_Client::has_feature( self::FEATURE ) ) {
			return 0;
		}

		$forms = Api_Client::forms();
		if ( is_wp_error( $forms ) ) {
			return 0;
		}

		$cursors   = Cast::array( get_option( self::CURSORS, array() ) );
		$announced = 0;

		foreach ( $forms as $form ) {
			if ( 'published' !== ( $form['status'] ?? '' ) ) {
				continue;
			}

			$id     = Cast::int( $form['id'] ?? 0 );
			$result = Api_Client::request( 'GET', 'forms/' . $id . '/responses?' . http_build_query( array( 'per_page' => self::PER_PAGE ) ) );
			if ( is_wp_error( $result ) ) {
				continue;
			}

			$fresh = self::fresh( Cast::rows( $result['responses'] ?? array() ), isset( $cursors[ $id ] ) ? Cast::int( $cursors[ $id ] ) : null );

			if ( isset( $cursors[ $id ] ) ) {
				foreach ( $fresh['responses'] as $response ) {
					/**
					 * A new response arrived on AwesomeFor.ms.
					 *
					 * @param array<string, mixed>       $response id, submitted_at and one value per column key.
					 * @param array<string, mixed>       $form     id, uuid, title, status and links of the form.
					 * @param list<array<string, mixed>>   $columns key, label and type of each column.
					 */
					do_action( 'awesomeforms_new_response', $response, $form, Cast::rows( $result['columns'] ?? array() ) );
					++$announced;
				}
			}

			$cursors[ $id ] = $fresh['cursor'];
			update_option( self::CURSORS, $cursors, false );
		}

		return $announced;
	}

	/**
	 * The responses newer than the cursor, oldest first; the first look at a form only sets the cursor.
	 *
	 * @param list<array<string, mixed>> $responses Newest first.
	 * @return array{responses: list<array<string, mixed>>, cursor: int}
	 */
	public static function fresh( array $responses, ?int $cursor ): array {
		$fresh = array();
		$top   = $cursor;

		foreach ( $responses as $response ) {
			$id  = Cast::int( $response['id'] ?? 0 );
			$top = null === $top ? $id : max( $top, $id );

			if ( null !== $cursor && $id > $cursor ) {
				$fresh[] = $response;
			}
		}

		usort(
			$fresh,
			function ( array $a, array $b ): int {
				return Cast::int( $a['id'] ?? 0 ) - Cast::int( $b['id'] ?? 0 );
			}
		);

		return array(
			'responses' => $fresh,
			'cursor'    => (int) $top,
		);
	}

	public static function forget(): void {
		wp_clear_scheduled_hook( self::EVENT );
		delete_option( self::CURSORS );
	}
}
