<?php
/**
 * Admin screen that moves the forms and entries of another forms plugin to AwesomeFor.ms.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Admin;
use AwesomeForms\Api_Client;
use AwesomeForms\Cast;
use AwesomeForms\Connection;

defined( 'ABSPATH' ) || exit;

class Admin_Page {

	const SLUG = 'awesomeforms-migration';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'wp_ajax_awesomeforms_migration_step', array( __CLASS__, 'ajax_step' ) );

		foreach ( array( 'start', 'validate', 'cancel', 'forget', 'switch', 'undo' ) as $action ) {
			add_action( 'admin_post_awesomeforms_migration_' . $action, array( __CLASS__, 'action_' . $action ) );
		}
	}

	public static function menu(): void {
		if ( ! Sources::available() ) {
			return;
		}

		add_submenu_page(
			Connection::CALLBACK_PAGE,
			__( 'Import your forms', 'awesomeforms' ),
			__( 'Import your forms', 'awesomeforms' ),
			Admin::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public static function action_start(): void {
		self::authorize();
		check_admin_referer( 'awesomeforms_migration_start' );
		$ids    = isset( $_POST['awesomeforms_forms'] ) ? self::absints( wp_unslash( $_POST['awesomeforms_forms'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absints() casts every id.
		$source = Sources::pick( isset( $_POST['awesomeforms_source'] ) && is_string( $_POST['awesomeforms_source'] ) ? sanitize_key( wp_unslash( $_POST['awesomeforms_source'] ) ) : '' );
		$result = null !== $source ? ( new Migration( $source ) )->start( $ids ) : new \WP_Error( 'awesomeforms_migration', __( 'No forms plugin to import from on this site.', 'awesomeforms' ) );

		if ( is_wp_error( $result ) ) {
			Admin::notice( 'error', $result->get_error_message() );
		}

		self::back();
	}

	public static function action_validate(): void {
		self::authorize();
		check_admin_referer( 'awesomeforms_migration_validate' );
		self::close( ( new Migration() )->validate(), __( 'The import is validated. You can now publish the imported forms.', 'awesomeforms' ) );
	}

	public static function action_cancel(): void {
		self::authorize();
		check_admin_referer( 'awesomeforms_migration_cancel' );
		$label = Migration::source_of( Migration::state() )->label();
		/* translators: %s: forms plugin name. */
		self::close( ( new Migration() )->cancel(), sprintf( __( 'The import is cancelled: AwesomeFor.ms deleted what it brought in. Your %s data is untouched.', 'awesomeforms' ), $label ) );
	}

	public static function action_forget(): void {
		self::authorize();
		check_admin_referer( 'awesomeforms_migration_forget' );
		$state = Migration::state();

		if ( 'open' !== ( $state['status'] ?? '' ) ) {
			Migration::forget();
		}

		self::back();
	}

	public static function action_switch(): void {
		self::authorize();
		check_admin_referer( 'awesomeforms_migration_switch' );
		$id   = isset( $_POST['awesomeforms_form'] ) && is_scalar( $_POST['awesomeforms_form'] ) ? absint( wp_unslash( $_POST['awesomeforms_form'] ) ) : 0;
		$form = Cast::map( Cast::map( Migration::state()['forms'] ?? array() )[ $id ] ?? null );
		$uuid = $form ? self::uuid( $form ) : null;

		if ( is_wp_error( $uuid ) || null === $uuid ) {
			Admin::notice( 'error', is_wp_error( $uuid ) ? $uuid->get_error_message() : __( 'This form was not imported.', 'awesomeforms' ) );
			self::back();
		}

		$published = Api_Client::request( 'POST', 'forms/' . Cast::int( $form['target'] ?? 0 ) . '/publish' );
		if ( is_wp_error( $published ) ) {
			Admin::notice( 'error', $published->get_error_message() );
			self::back();
		}

		$source  = Migration::source_of( Migration::state() );
		$changed = ( new Switchover( $source ) )->switch_form( $id, $uuid );
		/* translators: 1: forms plugin name, 2: number of pages changed. */
		Admin::notice( 'success', sprintf( _n( 'The AwesomeFor.ms form is published and replaces the %1$s form on %2$d page.', 'The AwesomeFor.ms form is published and replaces the %1$s form on %2$d pages.', $changed, 'awesomeforms' ), $source->label(), $changed ) );
		self::back();
	}

	public static function action_undo(): void {
		self::authorize();
		check_admin_referer( 'awesomeforms_migration_undo' );
		$id       = isset( $_POST['awesomeforms_form'] ) && is_scalar( $_POST['awesomeforms_form'] ) ? absint( wp_unslash( $_POST['awesomeforms_form'] ) ) : 0;
		$source   = Migration::source_of( Migration::state() );
		$restored = ( new Switchover( $source ) )->undo( $id );
		/* translators: 1: forms plugin name, 2: number of pages restored. */
		Admin::notice( 'success', sprintf( _n( '%2$d page shows the %1$s form again.', '%2$d pages show the %1$s form again.', $restored, 'awesomeforms' ), $source->label(), $restored ) );
		self::back();
	}

	/**
	 * @param array<string, mixed> $form
	 * @return string|\WP_Error|null
	 */
	private static function uuid( array $form ) {
		if ( ! empty( $form['uuid'] ) ) {
			return Cast::string( $form['uuid'] );
		}

		if ( empty( $form['target'] ) ) {
			return null;
		}

		$remote = Api_Client::request( 'GET', 'forms/' . Cast::int( $form['target'] ) );

		return is_wp_error( $remote ) ? $remote : Cast::string( $remote['uuid'] ?? '' );
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function render_switchover( array $state ): void {
		$source     = Migration::source_of( $state );
		$switchover = new Switchover( $source );
		$names      = array_column( $source->forms(), 'name', 'id' );

		/* translators: %s: forms plugin name. */
		echo '<h2>' . esc_html( sprintf( __( 'Replace the %s forms on your pages', 'awesomeforms' ), $source->label() ) ) . '</h2>';
		/* translators: %s: forms plugin name. */
		echo '<p>' . esc_html( sprintf( __( 'Each page that shows a %s form can show its AwesomeFor.ms copy instead: shortcodes, blocks and Elementor widgets are replaced, and the form is published. New responses then arrive on AwesomeFor.ms. Undo puts the pages back as they were.', 'awesomeforms' ), $source->label() ) ) . '</p>';
		echo '<table class="widefat striped awesomeforms-switchover"><thead><tr><th scope="col">' . esc_html__( 'Form', 'awesomeforms' ) . '</th><th scope="col">' . esc_html__( 'Pages', 'awesomeforms' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'awesomeforms' ) . '</th></tr></thead><tbody>';

		foreach ( array_keys( Cast::array( $state['forms'] ?? array() ) ) as $id ) {
			$usages   = $switchover->usages( (int) $id );
			$switched = array_filter( array_column( $usages, 'switched' ) );

			echo '<tr data-testid="awesomeforms-switchover-row">';
			echo '<td>' . esc_html( Cast::string( $names[ $id ] ?? $id ) ) . '</td><td>';
			if ( ! $usages ) {
				echo esc_html__( 'Not shown on any page.', 'awesomeforms' );
			}
			foreach ( $usages as $usage ) {
				echo '<a href="' . esc_url( $usage['edit'] ) . '">' . esc_html( '' !== $usage['title'] ? $usage['title'] : '#' . $usage['id'] ) . '</a>' . ( $usage['switched'] ? ' <span class="awesomeforms-switched">' . esc_html__( 'replaced', 'awesomeforms' ) . '</span>' : '' ) . '<br>';
			}
			echo '</td><td>';
			if ( count( $switched ) < count( $usages ) ) {
				self::button( 'switch', __( 'Replace on these pages', 'awesomeforms' ), 'button button-primary', array( 'awesomeforms_form' => (string) $id ) );
			}
			if ( $switched ) {
				self::button( 'undo', __( 'Undo', 'awesomeforms' ), 'button', array( 'awesomeforms_form' => (string) $id ) );
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string, mixed>|\WP_Error $result
	 */
	private static function close( $result, string $success ): void {
		Admin::notice( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : $success );
		self::back();
	}

	public static function ajax_step(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'awesomeforms' ) ), 403 );
		}

		check_ajax_referer( 'awesomeforms_migration_step' );

		$state = ( new Migration() )->step( 8.0 );

		wp_send_json_success( self::progress( $state ) );
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	public static function progress( array $state ): array {
		$forms = array();
		foreach ( Cast::array( $state['forms'] ?? array() ) as $id => $form ) {
			$form    = Cast::map( $form );
			$forms[] = array(
				'id'   => (int) $id,
				'sent' => Cast::int( $form['sent'] ?? 0 ),
				'done' => Cast::bool( $form['done'] ?? false ),
			);
		}

		return array(
			'forms'    => $forms,
			'finished' => ! empty( $state['finished'] ),
			'error'    => Cast::string( $state['error'] ?? '' ),
			'blocked'  => ! empty( $state['blocked'] ),
		);
	}

	/**
	 * @param mixed $value Posted value, one id or a list of them.
	 * @return list<int>
	 */
	private static function absints( $value ): array {
		$ids = array();

		foreach ( is_array( $value ) ? $value : array( $value ) as $id ) {
			$ids[] = absint( Cast::int( $id ) );
		}

		return $ids;
	}

	private static function authorize(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'awesomeforms' ), 403 );
		}
	}

	/**
	 * @return never
	 */
	private static function back(): void {
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * @param array<string, string> $fields Hidden fields to post along.
	 */
	private static function button( string $action, string $label, string $css_class = 'button', array $fields = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="awesomeforms-inline">';
		echo '<input type="hidden" name="action" value="awesomeforms_migration_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'awesomeforms_migration_' . $action );
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<button type="submit" class="' . esc_attr( $css_class ) . '" data-testid="awesomeforms-migration-' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button>';
		echo '</form> ';
	}

	public static function render(): void {
		echo '<div class="wrap awesomeforms-admin">';
		echo '<h1>' . esc_html__( 'Import your forms', 'awesomeforms' ) . '</h1>';
		Admin::flash();

		if ( ! Connection::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect this site to AwesomeFor.ms first, from the AwesomeFor.ms menu.', 'awesomeforms' ) . '</p></div>';

			return;
		}

		$state = Migration::state();

		if ( empty( $state['import'] ) ) {
			self::render_choice();
		} elseif ( 'open' === ( $state['status'] ?? '' ) && empty( $state['finished'] ) ) {
			self::render_running( $state );
		} else {
			self::render_report( $state );
		}

		echo '</div>';
	}

	private static function render_choice(): void {
		if ( ! Api_Client::has_feature( 'migrations' ) ) {
			echo '<div class="awesomeforms-card" data-testid="awesomeforms-migration-upgrade"><p>' . esc_html__( 'Your AwesomeFor.ms plan does not include the import of forms.', 'awesomeforms' ) . '</p>';
			echo '<a class="button button-primary" href="' . esc_url( Connection::service_url() . '/app/billing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the plans', 'awesomeforms' ) . '</a></div>';

			return;
		}

		$source = Sources::pick( isset( $_GET['source'] ) && is_string( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( null === $source ) {
			return;
		}
		self::render_sources( $source );
		$forms = $source->forms();

		echo '<div class="awesomeforms-card">';
		/* translators: %s: forms plugin name. */
		echo '<p>' . esc_html( sprintf( __( 'Each chosen form is recreated on AwesomeFor.ms as a draft, with all its entries and uploaded files. Nothing changes on this site: your %s forms keep working until you replace them.', 'awesomeforms' ), $source->label() ) ) . '</p>';
		echo '<p>' . esc_html__( 'Before you validate, AwesomeFor.ms compares its counts with this site: forms, entries, files and filled fields. You can cancel at any time: the import is then deleted from AwesomeFor.ms.', 'awesomeforms' ) . '</p>';
		echo '</div>';

		if ( ! $forms ) {
			/* translators: %s: forms plugin name. */
			echo '<p>' . esc_html( sprintf( __( 'No %s form on this site.', 'awesomeforms' ), $source->label() ) ) . '</p>';

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="awesomeforms_migration_start">';
		echo '<input type="hidden" name="awesomeforms_source" value="' . esc_attr( $source->id() ) . '">';
		wp_nonce_field( 'awesomeforms_migration_start' );
		echo '<table class="widefat striped awesomeforms-migration-forms"><thead><tr><td class="check-column"></td>';
		echo '<th scope="col">' . esc_html__( 'Form', 'awesomeforms' ) . '</th><th scope="col">' . esc_html__( 'Entries', 'awesomeforms' ) . '</th></tr></thead><tbody>';

		foreach ( $forms as $form ) {
			$input = 'awesomeforms-migration-form-' . (int) $form['id'];
			echo '<tr data-testid="awesomeforms-migration-form">';
			echo '<th scope="row" class="check-column"><input type="checkbox" id="' . esc_attr( $input ) . '" name="awesomeforms_forms[]" value="' . esc_attr( (string) $form['id'] ) . '" checked></th>';
			echo '<td><label for="' . esc_attr( $input ) . '">' . esc_html( $form['name'] ) . '</label></td>';
			echo '<td>' . esc_html( number_format_i18n( $form['entries'] ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary" data-testid="awesomeforms-migration-start">' . esc_html__( 'Start the import', 'awesomeforms' ) . '</button></p>';
		echo '</form>';
	}

	private static function render_sources( Source $current ): void {
		$available = Sources::available();
		if ( count( $available ) < 2 ) {
			return;
		}

		echo '<nav class="nav-tab-wrapper" data-testid="awesomeforms-migration-sources">';
		foreach ( $available as $source ) {
			$css_class = $source->id() === $current->id() ? 'nav-tab nav-tab-active' : 'nav-tab';
			echo '<a class="' . esc_attr( $css_class ) . '" href="' . esc_url( add_query_arg( 'source', $source->id(), self::url() ) ) . '">' . esc_html( $source->label() ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function render_running( array $state ): void {
		$forms = Migration::source_of( $state )->forms();
		$names = array_column( $forms, 'name', 'id' );
		$total = array_column( $forms, 'entries', 'id' );

		printf(
			'<div class="awesomeforms-card awesomeforms-migration-run" data-testid="awesomeforms-migration-run" data-ajax="%1$s" data-nonce="%2$s">',
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( wp_create_nonce( 'awesomeforms_migration_step' ) )
		);
		echo '<p class="awesomeforms-migration-status" role="status">' . esc_html__( 'Import in progress. Keep this page open: it continues by itself, and resumes where it stopped if you come back later.', 'awesomeforms' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Form', 'awesomeforms' ) . '</th><th scope="col">' . esc_html__( 'Entries sent', 'awesomeforms' ) . '</th></tr></thead><tbody>';

		foreach ( Cast::array( $state['forms'] ?? array() ) as $id => $form ) {
			printf(
				'<tr data-form="%1$d"><td>%2$s</td><td><progress max="%3$d" value="%4$d"></progress> <span class="awesomeforms-migration-count">%4$d</span> / %3$d</td></tr>',
				(int) $id,
				esc_html( Cast::string( $names[ $id ] ?? $id ) ),
				(int) ( $total[ $id ] ?? 0 ),
				absint( Cast::int( Cast::map( $form )['sent'] ?? 0 ) )
			);
		}

		echo '</tbody></table>';
		echo '<p class="awesomeforms-migration-error notice notice-error inline" hidden></p>';
		echo '<p class="awesomeforms-migration-plans" data-testid="awesomeforms-migration-plans" hidden><a class="button button-primary" href="' . esc_url( Connection::service_url() . '/app/billing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the plans', 'awesomeforms' ) . '</a></p>';
		echo '<p>';
		self::button( 'cancel', __( 'Cancel the import', 'awesomeforms' ) );
		echo '</p></div>';
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function render_report( array $state ): void {
		$status = Cast::string( $state['status'] ?? '' );
		$report = ( new Migration() )->report();

		if ( is_wp_error( $report ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $report->get_error_message() ) . '</p></div>';
			self::button( 'open' === $status ? 'cancel' : 'forget', 'open' === $status ? __( 'Cancel the import', 'awesomeforms' ) : __( 'Start a new import', 'awesomeforms' ) );

			return;
		}

		$reconciliation = Cast::map( $report['reconciliation'] ?? array() );
		$balanced       = ! empty( $reconciliation['balanced'] );

		if ( 'open' === $status ) {
			echo '<div class="notice inline ' . ( $balanced ? 'notice-success' : 'notice-warning' ) . '" data-testid="awesomeforms-migration-balance"><p>';
			echo $balanced
				? esc_html__( 'Every count matches this site. Check a few forms on AwesomeFor.ms, then validate the import.', 'awesomeforms' )
				: esc_html__( 'Some counts do not match this site. Open the detailed report to see which ones, then cancel the import and start again.', 'awesomeforms' );
			echo '</p></div>';
		} else {
			echo '<div class="notice inline notice-info" data-testid="awesomeforms-migration-closed"><p>';
			echo 'validated' === $status ? esc_html__( 'This import is validated.', 'awesomeforms' ) : esc_html__( 'This import is cancelled.', 'awesomeforms' );
			echo '</p></div>';
		}

		echo '<table class="widefat striped awesomeforms-migration-report"><thead><tr>';
		foreach ( array( __( 'Form', 'awesomeforms' ), __( 'Entries', 'awesomeforms' ), __( 'Files', 'awesomeforms' ), __( 'Gaps', 'awesomeforms' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( Cast::rows( $reconciliation['forms'] ?? array() ) as $form ) {
			$gaps     = count( Cast::array( $form['gaps'] ?? array() ) );
			$actual   = Cast::map( $form['actual'] ?? array() );
			$expected = Cast::map( $form['expected'] ?? array() );
			echo '<tr data-testid="awesomeforms-migration-report-row">';
			echo '<td>' . esc_html( Cast::string( $form['title'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( Cast::int( $actual['responses'] ?? 0 ) ) . ' / ' . number_format_i18n( Cast::int( $expected['responses'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( Cast::int( $actual['files'] ?? 0 ) + Cast::int( $actual['missing_files'] ?? 0 ) ) . ' / ' . number_format_i18n( Cast::int( $expected['files'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . ( $gaps ? '<strong>' . esc_html( number_format_i18n( $gaps ) ) . '</strong>' : '0' ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table><p>';

		if ( ! empty( $report['report_url'] ) ) {
			echo '<a class="button" href="' . esc_url( Connection::public_url( Cast::string( $report['report_url'] ) ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the detailed report', 'awesomeforms' ) . '</a> ';
		}

		if ( 'open' === $status ) {
			if ( $balanced ) {
				self::button( 'validate', __( 'Validate the import', 'awesomeforms' ), 'button button-primary' );
			}
			self::button( 'cancel', __( 'Cancel the import', 'awesomeforms' ) );
		} else {
			self::button( 'forget', __( 'Start a new import', 'awesomeforms' ) );
		}

		echo '</p>';

		if ( 'validated' === $status ) {
			self::render_switchover( $state );
		}
	}
}
