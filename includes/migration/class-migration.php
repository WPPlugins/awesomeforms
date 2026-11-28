<?php
/**
 * Moves a source plugin's forms and entries to AwesomeFor.ms in short steps that can resume after any interruption.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Api_Client;
use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

class Migration {

	const OPTION = 'awesomeforms_migration';

	const ENTRIES_PER_CALL = 100;

	const FILES_PER_CALL = 8;

	const BYTES_PER_CALL = 33554432;

	const THROTTLE_PAUSE = 2.0;

	const SIZE_CHECK_BUDGET = 20.0;

	/**
	 * @var Source
	 */
	private $source;

	/**
	 * @var callable
	 */
	private $sleep;

	public function __construct( ?Source $source = null, ?callable $sleep = null ) {
		$this->source = $source ?? self::source_of( self::state() );
		$this->sleep  = $sleep ?? 'usleep';
	}

	/**
	 * The source an import state was started from; imports saved before sources existed are Formidable ones.
	 *
	 * @param array<string, mixed> $state
	 */
	public static function source_of( array $state ): Source {
		$source = Sources::get( Cast::string( $state['source'] ?? Formidable_Source::SOURCE ) );

		return $source ?? new Formidable_Source();
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		return Cast::map( get_option( self::OPTION, array() ) );
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * @param list<int> $form_ids
	 * @return array<string, mixed>|\WP_Error
	 */
	public function start( array $form_ids ) {
		$current = self::state();
		if ( ! empty( $current['import'] ) && 'open' === ( $current['status'] ?? '' ) ) {
			return new \WP_Error( 'awesomeforms_migration', __( 'An import is already in progress: finish, validate or cancel it first.', 'awesomeforms' ) );
		}

		$known = array_column( $this->source->forms(), 'id' );
		$ids   = array_values( array_intersect( array_map( 'intval', $form_ids ), $known ) );

		if ( ! $ids ) {
			return new \WP_Error( 'awesomeforms_migration', __( 'Choose at least one form to import.', 'awesomeforms' ) );
		}

		$shortfall = $this->storage_shortfall( $ids );
		if ( $shortfall ) {
			return $shortfall;
		}

		$import = Api_Client::request(
			'POST',
			'imports',
			array(
				'source' => $this->source->id(),
				'label'  => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			)
		);

		if ( is_wp_error( $import ) ) {
			return $import;
		}

		$forms = array();
		foreach ( $ids as $id ) {
			$forms[ $id ] = array(
				'target' => null,
				'cursor' => 0,
				'files'  => array(),
				'done'   => false,
				'sent'   => 0,
			);
		}

		$state = array(
			'source'     => $this->source->id(),
			'import'     => Cast::string( $import['uuid'] ?? '' ),
			'report_url' => Cast::string( $import['report_url'] ?? '' ),
			'status'     => 'open',
			'forms'      => $forms,
			'error'      => null,
			'started_at' => time(),
		);
		self::save( $state );

		return $state;
	}

	/**
	 * Does as much work as fits in the time budget, then saves where it stopped.
	 *
	 * @return array<string, mixed>
	 */
	public function step( float $budget = 8.0 ): array {
		$state = self::state();

		if ( empty( $state['import'] ) || 'open' !== ( $state['status'] ?? '' ) ) {
			return $state;
		}

		$until            = microtime( true ) + $budget;
		$state['error']   = null;
		$state['blocked'] = false;
		$forms            = array_map( array( Cast::class, 'map' ), Cast::map( $state['forms'] ?? array() ) );
		$import           = Cast::string( $state['import'] );

		foreach ( array_keys( $forms ) as $id ) {
			if ( Cast::bool( $forms[ $id ]['done'] ?? false ) ) {
				continue;
			}

			while ( microtime( true ) < $until && ! Cast::bool( $forms[ $id ]['done'] ?? false ) ) {
				$result = $this->advance( $forms[ $id ], $import, (int) $id );

				if ( is_wp_error( $result ) && self::throttled( $result ) ) {
					$state['forms'] = $forms;
					self::save( $state );
					if ( microtime( true ) + self::THROTTLE_PAUSE >= $until ) {
						return $state;
					}
					$this->pause( self::THROTTLE_PAUSE );
					continue;
				}

				if ( is_wp_error( $result ) ) {
					$state['error']   = $result->get_error_message();
					$state['blocked'] = self::over_quota( $result );
					$state['forms']   = $forms;
					self::save( $state );

					return $state;
				}

				$state['forms'] = $forms;
				self::save( $state );
			}

			if ( microtime( true ) >= $until ) {
				return $state;
			}
		}

		$state['forms']    = $forms;
		$state['finished'] = true;
		self::save( $state );

		return $state;
	}

	/**
	 * The service asks to slow down: wait and carry on rather than stop the import.
	 */
	private static function throttled( \WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data ) && 429 === ( $data['status'] ?? null );
	}

	/**
	 * A plan limit is reached: retrying cannot help until the account changes plan.
	 */
	private static function over_quota( \WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data ) && 402 === ( $data['status'] ?? null );
	}

	/**
	 * Refuses to start when the files of the chosen forms do not fit in the storage left on the plan.
	 * Without the figures (older service, slow count), the import starts and the service still enforces the quota.
	 *
	 * @param list<int> $ids
	 */
	private function storage_shortfall( array $ids ): ?\WP_Error {
		$account = Api_Client::request( 'GET', 'me' );
		if ( is_wp_error( $account ) ) {
			return null;
		}

		$storage = Cast::map( $account['storage'] ?? null );
		if ( ! isset( $storage['used_bytes'], $storage['limit_bytes'] ) ) {
			return null;
		}

		$needed = $this->file_bytes( $ids );
		$left   = max( 0, Cast::int( $storage['limit_bytes'] ) - Cast::int( $storage['used_bytes'] ) );

		if ( null === $needed || $needed <= $left ) {
			return null;
		}

		return new \WP_Error(
			'awesomeforms_storage',
			sprintf(
				/* translators: 1: size of the files to import, 2: storage left on the plan. */
				__( 'The files of the chosen forms take %1$s, but your AwesomeFor.ms plan only has %2$s of storage left. Choose fewer forms, or move to a plan with more storage, then start the import again.', 'awesomeforms' ),
				size_format( $needed ),
				size_format( $left )
			),
			array( 'status' => 402 )
		);
	}

	/**
	 * Bytes of the files the forms would upload, or null when counting them takes too long.
	 *
	 * @param list<int> $ids
	 */
	public function file_bytes( array $ids ): ?int {
		$until = microtime( true ) + self::SIZE_CHECK_BUDGET;
		$bytes = 0;

		foreach ( $ids as $id ) {
			$after = 0;
			do {
				$entries = $this->source->entries( $id, $after, self::ENTRIES_PER_CALL );
				foreach ( $entries as $entry ) {
					foreach ( Cast::rows( $entry['files'] ?? array() ) as $file ) {
						$bytes += self::size_of( $file );
					}
					$after = Cast::int( $entry['source_ref'] ?? 0 );
				}

				$full = count( $entries ) === self::ENTRIES_PER_CALL;

				if ( microtime( true ) >= $until ) {
					return null;
				}
			} while ( $full );
		}

		return $bytes;
	}

	/**
	 * @param array<string, mixed> $file
	 */
	private static function size_of( array $file ): int {
		$path = self::path_of( $file );

		return null !== $path && is_readable( $path ) ? (int) filesize( $path ) : 0;
	}

	/**
	 * @param array<string, mixed> $file
	 */
	private static function path_of( array $file ): ?string {
		return isset( $file['path'] ) && is_string( $file['path'] ) ? $file['path'] : null;
	}

	private function pause( float $seconds ): void {
		call_user_func( $this->sleep, (int) ( $seconds * 1000000 ) );
	}

	/**
	 * @param array<string, mixed> $form
	 * @return true|\WP_Error
	 */
	private function advance( array &$form, string $import, int $id ) {
		if ( null === $form['target'] ) {
			$structure = $this->source->structure( $id );
			$result    = Api_Client::request(
				'POST',
				"imports/$import/forms",
				array(
					'source_ref'  => $structure['source_ref'],
					'title'       => $structure['title'],
					'description' => $structure['description'],
					'pages'       => $structure['pages'],
					'expected'    => $structure['expected'],
					'notes'       => $structure['notes'],
				),
				60
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$form['target'] = Cast::int( $result['id'] ?? 0 );
			$form['title']  = Cast::string( $result['title'] ?? '' );
			$form['uuid']   = Cast::string( $result['uuid'] ?? '' );

			return true;
		}

		$files = Cast::rows( $form['files'] ?? array() );

		if ( $files ) {
			$target  = Cast::int( $form['target'] );
			$results = Api_Client::upload_many(
				array_map(
					function ( array $file ) use ( $import, $target ): array {
						return $this->upload_of( $import, $target, $file );
					},
					$this->file_batch( $files )
				)
			);
			$error   = null;

			foreach ( $results as $index => $result ) {
				if ( is_wp_error( $result ) ) {
					$error = $error ?? $result;
					continue;
				}
				unset( $files[ $index ] );
			}
			$form['files'] = array_values( $files );

			return $error ?? true;
		}

		$entries = $this->source->entries( $id, Cast::int( $form['cursor'] ?? 0 ), self::ENTRIES_PER_CALL );

		if ( ! $entries ) {
			$form['done'] = true;

			return true;
		}

		$payload = array();
		foreach ( $entries as $entry ) {
			foreach ( Cast::rows( $entry['files'] ?? array() ) as $file ) {
				$files[] = array_merge( $file, array( 'response' => $entry['source_ref'] ?? null ) );
			}
			unset( $entry['files'] );
			$payload[] = $entry;
		}
		$form['files'] = $files;

		$result = Api_Client::request( 'POST', "imports/$import/forms/" . Cast::string( $form['target'] ) . '/responses', array( 'responses' => $payload ), 60 );

		if ( is_wp_error( $result ) ) {
			$form['files'] = array();

			return $result;
		}

		$form['cursor'] = Cast::int( $entries[ count( $entries ) - 1 ]['source_ref'] ?? 0 );
		$form['sent']   = Cast::int( $form['sent'] ?? 0 ) + count( $entries );

		return true;
	}

	/**
	 * The next files to send together, kept small enough to hold in memory at once.
	 *
	 * @param list<array<string, mixed>> $files
	 * @return list<array<string, mixed>>
	 */
	private function file_batch( array $files ): array {
		$batch = array();
		$bytes = 0;

		foreach ( $files as $file ) {
			$size = self::size_of( $file );
			if ( $batch && ( count( $batch ) >= self::FILES_PER_CALL || $bytes + $size > self::BYTES_PER_CALL ) ) {
				break;
			}
			$batch[] = $file;
			$bytes  += $size;
		}

		return $batch;
	}

	/**
	 * A file the source lists but cannot provide is declared missing, so the report shows it.
	 *
	 * @param array<string, mixed> $file
	 * @return array{path: string, fields: array<string, string>, file: ?string, name: string}
	 */
	private function upload_of( string $import, int $target, array $file ): array {
		$fields = array(
			'response'   => Cast::string( $file['response'] ?? '' ),
			'field'      => Cast::string( $file['field'] ?? '' ),
			'source_ref' => isset( $file['source_ref'] ) ? Cast::string( $file['source_ref'] ) : 'attachment:' . Cast::int( $file['attachment'] ?? 0 ),
			'name'       => Cast::string( $file['name'] ?? '' ),
		);
		$path   = self::path_of( $file );
		$url    = "imports/$import/forms/$target/files";

		if ( null === $path || ! is_readable( $path ) ) {
			return array(
				'path'   => $url,
				'fields' => array_merge( $fields, array( 'missing' => '1' ) ),
				'file'   => null,
				'name'   => '',
			);
		}

		return array(
			'path'   => $url,
			'fields' => array_merge( $fields, array( 'sha256' => (string) hash_file( 'sha256', $path ) ) ),
			'file'   => $path,
			'name'   => $fields['name'],
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function report() {
		$state = self::state();

		if ( empty( $state['import'] ) ) {
			return new \WP_Error( 'awesomeforms_migration', __( 'No import in progress.', 'awesomeforms' ) );
		}

		return Api_Client::request( 'GET', 'imports/' . Cast::string( $state['import'] ) );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function validate() {
		return $this->close( 'validate', 'validated' );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function cancel() {
		return $this->close( 'cancel', 'cancelled' );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function close( string $action, string $status ) {
		$state = self::state();

		if ( empty( $state['import'] ) ) {
			return new \WP_Error( 'awesomeforms_migration', __( 'No import in progress.', 'awesomeforms' ) );
		}

		$result = Api_Client::request( 'POST', 'imports/' . Cast::string( $state['import'] ) . '/' . $action, null, 120 );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$state['status'] = $status;
		self::save( $state );

		return $result;
	}

	public static function forget(): void {
		delete_option( self::OPTION );
	}
}
