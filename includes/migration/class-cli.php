<?php
/**
 * WP-CLI commands to run an import without a browser.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;
use AwesomeForms\Connection;

defined( 'ABSPATH' ) || exit;

class Cli {

	/**
	 * Lists the forms that can be imported.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : Forms plugin to read (formidable…). The first one present when omitted.
	 *
	 * @subcommand forms
	 *
	 * @param list<string>          $args Positional arguments.
	 * @param array<string, string> $assoc Named arguments.
	 */
	public function forms( array $args, array $assoc ): void {
		\WP_CLI\Utils\format_items( 'table', self::source( $assoc )->forms(), array( 'id', 'name', 'entries' ) );
	}

	/**
	 * @param array<string, string> $assoc
	 */
	private static function source( array $assoc ): Source {
		$source = Sources::pick( (string) ( $assoc['source'] ?? '' ) );

		if ( null === $source || ( isset( $assoc['source'] ) && $source->id() !== $assoc['source'] ) ) {
			\WP_CLI::error( 'No such forms plugin on this site.' );
		}

		return $source;
	}

	/**
	 * Connects the site with a personal access token.
	 *
	 * ## OPTIONS
	 *
	 * <token>
	 * : Personal access token from the AwesomeFor.ms settings.
	 *
	 * @param list<string> $args Positional arguments.
	 */
	public function token( array $args ): void {
		Connection::use_personal_token( $args[0] );
		\WP_CLI::success( 'Token saved.' );
	}

	/**
	 * Starts an import, then runs it to the end.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Form ids of the source. All its forms when omitted.
	 *
	 * [--source=<source>]
	 * : Forms plugin to read (formidable…). The first one present when omitted.
	 *
	 * [--resume]
	 * : Continue the import in progress instead of starting one.
	 *
	 * @param list<string>          $args Positional arguments.
	 * @param array<string, string> $assoc Named arguments.
	 */
	public function migrate( array $args, array $assoc ): void {
		$migration = new Migration();

		if ( empty( $assoc['resume'] ) ) {
			$source    = self::source( $assoc );
			$migration = new Migration( $source );
			$ids       = $args ? array_map( 'intval', $args ) : array_column( $source->forms(), 'id' );
			$state     = $migration->start( $ids );
			if ( is_wp_error( $state ) ) {
				\WP_CLI::error( $state->get_error_message() );
			}
		}

		do {
			$state = $migration->step( 30.0 );
			$sent  = 0;
			foreach ( Cast::rows( $state['forms'] ?? array() ) as $form ) {
				$sent += Cast::int( $form['sent'] ?? 0 );
			}
			\WP_CLI::log( sprintf( '%d entries sent', $sent ) );
			if ( ! empty( $state['error'] ) ) {
				\WP_CLI::error( Cast::string( $state['error'] ) );
			}
		} while ( empty( $state['finished'] ) && 'open' === ( $state['status'] ?? '' ) );

		$this->report();
	}

	/**
	 * Shows the reconciliation of the import in progress.
	 */
	public function report(): void {
		$report = ( new Migration() )->report();

		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
		}

		$rows           = array();
		$reconciliation = Cast::map( $report['reconciliation'] ?? array() );
		foreach ( Cast::rows( $reconciliation['forms'] ?? array() ) as $form ) {
			$actual   = Cast::map( $form['actual'] ?? array() );
			$expected = Cast::map( $form['expected'] ?? array() );
			$rows[]   = array(
				'title'     => Cast::string( $form['title'] ?? '' ),
				'responses' => Cast::string( $actual['responses'] ?? '' ) . ' / ' . Cast::string( $expected['responses'] ?? '?' ),
				'files'     => Cast::string( $actual['files'] ?? '' ) . ' + ' . Cast::string( $actual['missing_files'] ?? '' ) . ' / ' . Cast::string( $expected['files'] ?? '?' ),
				'gaps'      => count( Cast::array( $form['gaps'] ?? array() ) ),
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'title', 'responses', 'files', 'gaps' ) );
		\WP_CLI::log( ! empty( $reconciliation['balanced'] ) ? 'Balanced: every count matches the source.' : 'Not balanced yet.' );
		\WP_CLI::log( Cast::string( $report['report_url'] ?? '' ) );
	}

	/**
	 * Validates the import once every count matches.
	 */
	public function validate(): void {
		$this->close( ( new Migration() )->validate() );
	}

	/**
	 * Cancels the import: AwesomeFor.ms deletes what it brought in.
	 */
	public function cancel(): void {
		$this->close( ( new Migration() )->cancel() );
	}

	/**
	 * @param array<string, mixed>|\WP_Error $result
	 */
	private function close( $result ): void {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( Cast::string( $result['status'] ?? '' ) );
	}
}
