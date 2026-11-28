<?php
/**
 * Reads the messages Flamingo saved for Contact Form 7, trash and spam included, without writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

class Contact_Form_7_Flamingo {

	const POST_TYPE = 'flamingo_inbound';

	const TAXONOMY = 'flamingo_inbound_channel';

	const SPAM = 'flamingo-spam';

	/**
	 * @var \wpdb
	 */
	private $db;

	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	public function available(): bool {
		return null !== $this->db->get_var( $this->db->prepare( "SELECT ID FROM {$this->db->posts} WHERE post_type = %s LIMIT 1", self::POST_TYPE ) );
	}

	/**
	 * Channel terms, as term_taxonomy_id by term id and by slug.
	 *
	 * @return array{by_term: array<int, int>, by_slug: array<string, int>}
	 */
	public function channels(): array {
		$rows = Cast::rows(
			$this->db->get_results(
				$this->db->prepare(
					"SELECT t.term_id, t.slug, tt.term_taxonomy_id FROM {$this->db->terms} t JOIN {$this->db->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s",
					self::TAXONOMY
				),
				ARRAY_A
			)
		);
		$by   = array(
			'by_term' => array(),
			'by_slug' => array(),
		);

		foreach ( $rows as $row ) {
			$by['by_term'][ Cast::int( $row['term_id'] ) ] = Cast::int( $row['term_taxonomy_id'] );
			$by['by_slug'][ Cast::string( $row['slug'] ) ] = Cast::int( $row['term_taxonomy_id'] );
		}

		return $by;
	}

	/**
	 * Every message, whatever its status, for the total the import is reconciled against.
	 */
	public function total(): int {
		return Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->posts} WHERE post_type = %s", self::POST_TYPE ) ) );
	}

	/**
	 * @param array<string, mixed> $scope
	 */
	public function count( array $scope ): int {
		return Cast::int( $this->db->get_var( "SELECT COUNT(*) FROM {$this->db->posts} p WHERE " . $this->where( $scope ) ) );
	}

	/**
	 * @param array<string, mixed> $scope
	 * @return array<string, int> Post status => number of messages.
	 */
	public function statuses( array $scope ): array {
		$rows     = Cast::rows( $this->db->get_results( "SELECT p.post_status, COUNT(*) AS total FROM {$this->db->posts} p WHERE " . $this->where( $scope ) . ' GROUP BY p.post_status', ARRAY_A ) );
		$statuses = array();

		foreach ( $rows as $row ) {
			$statuses[ Cast::string( $row['post_status'] ) ] = Cast::int( $row['total'] );
		}

		return $statuses;
	}

	/**
	 * Lower-cased field names found in the messages of the scope.
	 *
	 * @param array<string, mixed> $scope
	 * @return list<string>
	 */
	public function keys( array $scope ): array {
		$like = $this->db->esc_like( '_field_' ) . '%';
		$rows = $this->db->get_col(
			$this->db->prepare(
				"SELECT DISTINCT m.meta_key FROM {$this->db->postmeta} m JOIN {$this->db->posts} p ON p.ID = m.post_id WHERE " . $this->where( $scope ) . ' AND m.meta_key LIKE %s',
				$like
			)
		);

		return array_values(
			array_map(
				function ( $meta_key ): string {
					return (string) substr( Cast::string( $meta_key ), 7 );
				},
				Cast::list( $rows )
			)
		);
	}

	/**
	 * Messages with a non-empty value per field, counted in SQL independently of the conversion.
	 *
	 * @param array<string, mixed> $scope
	 * @param list<string>         $keys
	 * @param list<string>         $zero_is_empty
	 * @return array<string, int>
	 */
	public function counts( array $scope, array $keys, array $zero_is_empty ): array {
		$counts = array();
		$where  = $this->where( $scope );

		foreach ( $keys as $key ) {
			$meta   = '_field_' . $key;
			$zero   = in_array( $key, $zero_is_empty, true ) ? " AND m.meta_value <> '0'" : '';
			$plain  = Cast::int(
				$this->db->get_var(
					$this->db->prepare(
						"SELECT COUNT(DISTINCT m.post_id) FROM {$this->db->postmeta} m JOIN {$this->db->posts} p ON p.ID = m.post_id WHERE $where AND m.meta_key = %s AND m.meta_value <> '' AND m.meta_value NOT LIKE 'a:%%'$zero",
						$meta
					)
				)
			);
			$arrays = Cast::rows(
				$this->db->get_results(
					$this->db->prepare(
						"SELECT m.post_id, m.meta_value FROM {$this->db->postmeta} m JOIN {$this->db->posts} p ON p.ID = m.post_id WHERE $where AND m.meta_key = %s AND m.meta_value LIKE 'a:%%'",
						$meta
					),
					ARRAY_A
				)
			);

			foreach ( $arrays as $row ) {
				if ( Contact_Form_7_Source::filled( maybe_unserialize( Cast::string( $row['meta_value'] ) ), in_array( $key, $zero_is_empty, true ) ) ) {
					++$plain;
				}
			}

			if ( $plain > 0 ) {
				$counts[ $key ] = $plain;
			}
		}

		return $counts;
	}

	/**
	 * Messages with an id above $after, in id order.
	 *
	 * @param array<string, mixed> $scope
	 * @return list<array{id: int, post: array<string, mixed>, fields: array<string, mixed>, metas: array<string, mixed>, channels: list<string>, names: list<string>}>
	 */
	public function messages( array $scope, int $after, int $limit ): array {
		$posts = Cast::rows(
			$this->db->get_results(
				$this->db->prepare(
					"SELECT p.* FROM {$this->db->posts} p WHERE " . $this->where( $scope ) . ' AND p.ID > %d ORDER BY p.ID LIMIT %d',
					$after,
					$limit
				),
				ARRAY_A
			)
		);

		if ( array() === $posts ) {
			return array();
		}

		$ids   = array_map( array( Cast::class, 'int' ), wp_list_pluck( $posts, 'ID' ) );
		$list  = implode( ',', $ids );
		$metas = array();
		$terms = array();

		foreach ( Cast::rows( $this->db->get_results( "SELECT post_id, meta_key, meta_value FROM {$this->db->postmeta} WHERE post_id IN ($list)", ARRAY_A ) ) as $row ) {
			$metas[ Cast::int( $row['post_id'] ) ][ Cast::string( $row['meta_key'] ) ] = maybe_unserialize( Cast::string( $row['meta_value'] ) );
		}

		foreach ( Cast::rows(
			$this->db->get_results(
				$this->db->prepare(
					"SELECT tr.object_id, t.slug FROM {$this->db->term_relationships} tr JOIN {$this->db->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN {$this->db->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND tr.object_id IN ($list)",
					self::TAXONOMY
				),
				ARRAY_A
			)
		) as $row ) {
			$terms[ Cast::int( $row['object_id'] ) ][] = Cast::string( $row['slug'] );
		}

		$messages = array();
		foreach ( $posts as $post ) {
			$id    = Cast::int( $post['ID'] );
			$own   = $metas[ $id ] ?? array();
			$names = Cast::map( $own['_fields'] ?? null );
			$data  = array();

			foreach ( $names as $name => $value ) {
				$data[ Cast::string( Contact_Form_7_Template::key( $name ) ) ] = $value;
			}
			foreach ( $own as $meta_key => $value ) {
				if ( 0 === strpos( $meta_key, '_field_' ) ) {
					$data[ (string) substr( $meta_key, 7 ) ] = $value;
					unset( $own[ $meta_key ] );
				}
			}

			unset( $own['_fields'], $post['post_content'] );

			$messages[] = array(
				'id'       => $id,
				'post'     => $post,
				'fields'   => $data,
				'metas'    => $own,
				'channels' => $terms[ $id ] ?? array(),
				'names'    => array_keys( $names ),
			);
		}

		return $messages;
	}

	/**
	 * @param array<string, mixed> $scope
	 */
	private function where( array $scope ): string {
		$where = Cast::string( $this->db->prepare( 'p.post_type = %s', self::POST_TYPE ) );

		if ( ! empty( $scope['unassigned'] ) ) {
			$owned = array_map( array( Cast::class, 'int' ), Cast::list( $scope['owned'] ?? null ) );

			return array() !== $owned ? "$where AND p.ID NOT IN (SELECT object_id FROM {$this->db->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', $owned ) . '))' : $where;
		}

		$terms = array_map( array( Cast::class, 'int' ), Cast::list( $scope['terms'] ?? null ) );

		return array() !== $terms ? "$where AND p.ID IN (SELECT object_id FROM {$this->db->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', $terms ) . '))' : '1 = 0';
	}
}
