<?php
/**
 * Reads the submissions CFDB7 saved for Contact Form 7, without writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

class Contact_Form_7_Cfdb7 {

	const FILE_SUFFIX = 'cfdb7_file';

	const STATUS_KEY = 'cfdb7_status';

	const CHUNK = 500;

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var string
	 */
	private $table;

	public function __construct( \wpdb $db ) {
		// CFDB7 exposes its own filter for the database it reads, which this reader follows.
		$filtered    = apply_filters( 'cfdb7_database', $db ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->db    = $filtered instanceof \wpdb ? $filtered : $db;
		$this->table = $this->db->prefix . 'db7_forms';
	}

	public function available(): bool {
		return $this->table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->table ) )
			&& null !== $this->db->get_var( "SELECT form_id FROM {$this->table} LIMIT 1" );
	}

	public function total(): int {
		return Cast::int( $this->db->get_var( "SELECT COUNT(*) FROM {$this->table}" ) );
	}

	/**
	 * @param array<string, mixed> $scope
	 */
	public function count( array $scope ): int {
		return Cast::int( $this->db->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE " . $this->where( $scope ) ) );
	}

	/**
	 * Submissions with an id above $after, in id order, with their saved values.
	 *
	 * @param array<string, mixed> $scope
	 * @return list<array{id: int, row: array<string, mixed>, values: array<string, mixed>|null}>
	 */
	public function submissions( array $scope, int $after, int $limit ): array {
		$rows = Cast::rows(
			$this->db->get_results(
				$this->db->prepare( "SELECT * FROM {$this->table} WHERE " . $this->where( $scope ) . ' AND form_id > %d ORDER BY form_id LIMIT %d', $after, $limit ),
				ARRAY_A
			)
		);

		return array_map(
			function ( array $row ): array {
				return array(
					'id'     => Cast::int( $row['form_id'] ),
					'row'    => $row,
					'values' => self::values( $row['form_value'] ),
				);
			},
			$rows
		);
	}

	/**
	 * One pass over the submissions of the scope: field names, non-empty values per field and
	 * saved files, read straight from the saved values.
	 *
	 * @param array<string, mixed> $scope
	 * @param list<string>         $zero_is_empty
	 * @return array{keys: array<string, string>, files: array<string, int>, counts: array<string, int>, unreadable: int}
	 */
	public function scan( array $scope, array $zero_is_empty ): array {
		$result = array(
			'keys'       => array(),
			'files'      => array(),
			'counts'     => array(),
			'unreadable' => 0,
		);
		$after  = 0;

		do {
			$rows  = $this->submissions( $scope, $after, self::CHUNK );
			$count = count( $rows );

			foreach ( $rows as $row ) {
				$after = $row['id'];
				if ( null === $row['values'] ) {
					++$result['unreadable'];
				}
				foreach ( $row['values'] ?? array() as $key => $value ) {
					$this->tally( $result, (string) $key, $value, $zero_is_empty );
				}
			}
		} while ( self::CHUNK === $count );

		return $result;
	}

	/**
	 * @param array{keys: array<string, string>, files: array<string, int>, counts: array<string, int>, unreadable: int} $result
	 * @param-out array{keys: array<string, string>, files: array<string, int>, counts: array<string, int>, unreadable: int} $result
	 * @param mixed                                                                                                         $value
	 * @param list<string>                                                                                                  $zero_is_empty
	 */
	private function tally( array &$result, string $key, $value, array $zero_is_empty ): void {
		if ( self::STATUS_KEY === $key ) {
			return;
		}

		$is_file = strlen( $key ) > strlen( self::FILE_SUFFIX ) && self::FILE_SUFFIX === substr( $key, -strlen( self::FILE_SUFFIX ) );
		$base    = $is_file ? (string) substr( $key, 0, -strlen( self::FILE_SUFFIX ) ) : $key;
		$lower   = Cast::string( Contact_Form_7_Template::key( $base ) );

		if ( '' === $lower ) {
			return;
		}

		$result['keys'][ $lower ] = $result['keys'][ $lower ] ?? $base;

		if ( $is_file ) {
			if ( is_string( $value ) && '' !== $value ) {
				$result['files'][ $lower ] = ( $result['files'][ $lower ] ?? 0 ) + 1;
			}
			return;
		}

		if ( Contact_Form_7_Source::filled( $value, in_array( $lower, $zero_is_empty, true ) ) ) {
			$result['counts'][ $lower ] = ( $result['counts'][ $lower ] ?? 0 ) + 1;
		}
	}

	/**
	 * @param mixed $serialized
	 * @return array<string, mixed>|null Null when the saved text cannot be read back.
	 */
	public static function values( $serialized ): ?array {
		// Corrupt rows are expected here and mean null; objects are refused outright.
		$values = is_string( $serialized ) ? @unserialize( $serialized, array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged

		return is_array( $values ) ? Cast::map( $values ) : null;
	}

	/**
	 * CFDB7 saves quotes and slashes as entities.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function decode( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'decode' ), $value );
		}

		return is_string( $value ) ? strtr(
			$value,
			array(
				'&quot;' => '"',
				'&#039;' => "'",
				'&#047;' => '/',
				'&#092;' => '\\',
			)
		) : $value;
	}

	public static function file_path( string $name ): ?string {
		$uploads = wp_upload_dir();
		$path    = $uploads['basedir'] . '/cfdb7_uploads/' . wp_basename( $name );

		return is_readable( $path ) ? $path : null;
	}

	/**
	 * @param array<string, mixed> $scope
	 */
	private function where( array $scope ): string {
		if ( ! empty( $scope['unassigned'] ) ) {
			$forms = array_map( array( Cast::class, 'int' ), Cast::list( $scope['forms'] ?? null ) );

			return array() !== $forms ? 'form_post_id NOT IN (' . implode( ',', $forms ) . ')' : '1 = 1';
		}

		return 'form_post_id = ' . Cast::int( $scope['form'] ?? null );
	}
}
