<?php
/**
 * Reads Gravity Forms (2.3+) tables without ever writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

defined( 'ABSPATH' ) || exit;

use AwesomeForms\Cast;

/**
 * @phpstan-type Target array{name: string, gf: string, target: string, choices: array<string, string>, rows: array<string, string>, consent: string}
 * @phpstan-type Kind array{type: string, gf: string, degraded: bool}
 * @phpstan-type Choices array{map: array<string, string>, labels: list<string>}
 * @phpstan-type Draft array{ref: int, row: array<string, mixed>, submission: array<string, mixed>, meta: array<string, string>}
 * @phpstan-type Structure array{source_ref: string, title: string, description: ?string, pages: list<array<string, mixed>>, expected: array{responses: int, files: int, fields: array<string, int>}, notes: array<string, list<mixed>>, map: array<int, Target>}
 */
class Gravity_Forms_Source implements Source {

	const SOURCE = 'gravity_forms';

	const DRAFT_BASE = 1000000000000000;

	const MAX_BYTES = 250000;

	const STARRED_FIELD = 'gf_starred';

	const NOTES_FIELD = 'gf_notes';

	const PAYMENT_FIELD = 'gf_payment';

	/**
	 * Gravity Forms type => AwesomeFor.ms type, for fields taken over as is.
	 *
	 * @var array<string, string>
	 */
	const SAME = array(
		'text'         => 'text',
		'textarea'     => 'textarea',
		'email'        => 'email',
		'number'       => 'number',
		'phone'        => 'phone',
		'website'      => 'url',
		'date'         => 'date',
		'select'       => 'select',
		'radio'        => 'radio',
		'checkbox'     => 'checkbox',
		'multiselect'  => 'checkbox',
		'hidden'       => 'hidden',
		'fileupload'   => 'file',
		'address'      => 'address',
		'post_title'   => 'text',
		'post_content' => 'textarea',
		'post_excerpt' => 'textarea',
	);

	const TEXTUAL = array( 'time', 'rank', 'rating', 'post_tags', 'post_category', 'post_image', 'post_custom_field', 'creditcard', 'singleproduct', 'hiddenproduct', 'calculation', 'price', 'total', 'singleshipping', 'name' );

	const PRICING = array( 'product', 'option', 'shipping', 'quantity' );

	const INPUT_TYPED = array( 'survey', 'poll', 'quiz', 'product', 'option', 'shipping', 'quantity', 'post_custom_field' );

	const SKIPPED = array( 'captcha', 'honeypot', 'submit', 'page' );

	const ADDRESS_PARTS = array(
		'1' => 'street',
		'2' => 'street2',
		'3' => 'city',
		'4' => 'state',
		'5' => 'postal_code',
		'6' => 'country',
	);

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var array<int, Structure>
	 */
	private $structures = array();

	/**
	 * @var array<int, list<Draft>>
	 */
	private $drafts = array();

	/**
	 * @param \wpdb|null $db Database handle, WordPress's own by default.
	 */
	public function __construct( $db = null ) {
		global $wpdb;
		/** @var \wpdb $wpdb */
		$this->db = null !== $db ? $db : $wpdb;
	}

	public function id(): string {
		return self::SOURCE;
	}

	public function label(): string {
		return 'Gravity Forms';
	}

	public function needle(): string {
		return 'gravity';
	}

	public function site_ref(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ':';
	}

	public function available(): bool {
		return $this->has_table( 'gf_entry' ) && $this->has_table( 'gf_form' );
	}

	/**
	 * Forms not in the trash, with their number of entries (every status) and saved drafts.
	 *
	 * @return list<array{id: int, name: string, entries: int}>
	 */
	public function forms(): array {
		$rows = Cast::rows(
			$this->db->get_results(
				"SELECT f.id, f.title, (SELECT COUNT(*) FROM {$this->db->prefix}gf_entry e WHERE e.form_id = f.id) AS entries
				FROM {$this->db->prefix}gf_form f
				WHERE f.is_trash = 0
				ORDER BY f.id",
				ARRAY_A
			)
		);

		return array_map(
			function ( array $row ): array {
				$id = Cast::int( $row['id'] ?? null );

				return array(
					'id'      => $id,
					'name'    => $this->text( $row['title'] ?? null ),
					'entries' => Cast::int( $row['entries'] ?? null ) + $this->draft_count( $id ),
				);
			},
			$rows
		);
	}

	/**
	 * @return Structure
	 */
	public function structure( int $form_id ): array {
		if ( isset( $this->structures[ $form_id ] ) ) {
			return $this->structures[ $form_id ];
		}

		$meta  = $this->display_meta( $form_id );
		$title = $this->text( $this->db->get_var( $this->db->prepare( "SELECT title FROM {$this->db->prefix}gf_form WHERE id = %d", $form_id ) ) );
		/** @var array<string, list<mixed>> $notes */
		$notes  = array(
			'kept'     => array(),
			'degraded' => array(),
			'dropped'  => array(),
		);
		$titles = Cast::array( Cast::map( $meta['pagination'] ?? null )['pages'] ?? null );
		$pages  = array();
		$page   = array(
			'title'  => $this->blank_to_null( $this->text( $titles[0] ?? '' ) ),
			'fields' => array(),
		);
		/** @var array<int, Target> $map */
		$map = array();
		/** @var array<string, bool> $used */
		$used   = array();
		$break  = 0;
		$priced = false;

		foreach ( Cast::list( $meta['fields'] ?? null ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$field = Cast::map( $field );
			$type  = Cast::string( $field['type'] ?? '' );

			if ( 'page' === $type ) {
				if ( $page['fields'] ) {
					$pages[] = $page;
				}
				++$break;
				$page = array(
					'title'  => $this->blank_to_null( $this->text( $titles[ $break ] ?? '' ) ),
					'fields' => array(),
				);
				continue;
			}

			$priced    = $priced || in_array( $type, array( 'product', 'total', 'creditcard', 'shipping' ), true );
			$converted = $this->convert( $field, $notes, $used, $map );

			if ( null !== $converted ) {
				$page['fields'][] = $converted;
			}
		}

		$payments = $this->count_payments( $form_id );
		$legacy   = array(
			array(
				'type'  => 'hidden',
				'label' => __( 'Starred (imported)', 'awesomeforms' ),
				'name'  => self::STARRED_FIELD,
			),
			array(
				'type'  => 'hidden',
				'label' => __( 'Entry notes (imported)', 'awesomeforms' ),
				'name'  => self::NOTES_FIELD,
			),
		);
		if ( $priced || $payments > 0 ) {
			$legacy[]            = array(
				'type'  => 'hidden',
				'label' => __( 'Online payment (imported)', 'awesomeforms' ),
				'name'  => self::PAYMENT_FIELD,
			);
			$notes['degraded'][] = array(
				'field' => __( 'Online payment', 'awesomeforms' ),
				'how'   => __( 'The status, amount, method and transaction of each payment are kept in a hidden field; the form no longer takes payments or computes prices.', 'awesomeforms' ),
			);
		}
		foreach ( $legacy as $field ) {
			$page['fields'][] = $field;
		}
		$notes['degraded'][] = array(
			'field' => __( 'Stars and notes of the entries', 'awesomeforms' ),
			'how'   => __( 'The star and the notes of each entry are kept in hidden fields.', 'awesomeforms' ),
		);

		$this->status_notes( $form_id, $notes );

		$pages[] = $page;

		$structure = array(
			'source_ref'  => $this->site_ref() . self::SOURCE . ':' . $form_id,
			'title'       => Cast::filled( $title, __( 'Imported form', 'awesomeforms' ) ),
			'description' => $this->blank_to_null( $this->text( $meta['description'] ?? '' ) ),
			'pages'       => $pages,
			'expected'    => $this->expected( $form_id, $map, $payments ),
			'notes'       => $notes,
			'map'         => $map,
		);

		$this->structures[ $form_id ] = $structure;

		return $structure;
	}

	/**
	 * Entries after a given id as import payloads, then the saved drafts (their reference is above every entry id).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries( int $form_id, int $after_id, int $limit ): array {
		$structure = $this->structure( $form_id );
		$rows      = Cast::rows(
			$this->db->get_results(
				$this->db->prepare(
					"SELECT * FROM {$this->db->prefix}gf_entry WHERE form_id = %d AND id > %d ORDER BY id LIMIT %d",
					$form_id,
					$after_id,
					$limit
				),
				ARRAY_A
			)
		);
		$entries   = array();

		if ( array() !== $rows ) {
			$ids   = array_map(
				function ( array $row ): int {
					return Cast::int( $row['id'] ?? null );
				},
				$rows
			);
			$metas = $this->metas( $ids );
			$notes = $this->notes( $ids );

			foreach ( $rows as $row ) {
				$id        = Cast::int( $row['id'] ?? null );
				$entries[] = $this->entry( $structure, $row, $metas[ $id ] ?? array(), $notes[ $id ] ?? array() );
			}
		}

		if ( count( $entries ) < $limit ) {
			foreach ( $this->drafts( $form_id ) as $draft ) {
				if ( $draft['ref'] > $after_id && count( $entries ) < $limit ) {
					$entries[] = $this->draft_entry( $structure, $draft );
				}
			}
		}

		return $entries;
	}

	public function replace_in_content( string $content, int $form_id, string $replacement ): string {
		return self::replace_markup( $content, $form_id, $replacement );
	}

	public function replace_in_layout( string $layout, int $form_id, string $replacement ): string {
		if ( false === stripos( $layout, 'gravity' ) && false === stripos( $layout, 'gform' ) ) {
			return $layout;
		}

		$layout = Switchover::replace_widgets(
			$layout,
			function ( array $element ) use ( $form_id ): bool {
				return self::is_widget_of( $element, $form_id );
			},
			$replacement,
			array( 'form_id', 'formId', 'form', 'title', 'description' )
		);

		$tree = json_decode( $layout, true );
		if ( ! is_array( $tree ) ) {
			return $layout;
		}

		$changed = false;
		array_walk_recursive(
			$tree,
			function ( &$value ) use ( $form_id, $replacement, &$changed ) {
				if ( is_string( $value ) ) {
					$replaced = self::replace_markup( $value, $form_id, $replacement );
					if ( $replaced !== $value ) {
						$value   = $replaced;
						$changed = true;
					}
				}
			}
		);

		return $changed ? (string) wp_json_encode( $tree ) : $layout;
	}

	/**
	 * Gravity Forms shortcodes and blocks of the form become $replacement.
	 */
	public static function replace_markup( string $content, int $form_id, string $replacement ): string {
		$content = (string) preg_replace_callback(
			'/\[gravityforms?\b[^\]]*?\bid=(["\']?)' . $form_id . '\1(?=[\s\]\/])[^\]]*\]/i',
			function () use ( $replacement ): string {
				return $replacement;
			},
			$content
		);

		return (string) preg_replace_callback(
			'/<!--\s+wp:gravityforms\/form\s+\{[^}]*"formId"\s*:\s*(?:"' . $form_id . '"|' . $form_id . '(?=[,}\s]))[^}]*\}\s+\/-->/',
			function () use ( $replacement ): string {
				return '<!-- wp:shortcode -->' . $replacement . '<!-- /wp:shortcode -->';
			},
			$content
		);
	}

	/**
	 * @param array<string, mixed> $element
	 */
	private static function is_widget_of( array $element, int $form_id ): bool {
		$type = strtolower( Cast::string( $element['widgetType'] ?? '' ) );

		if ( '' === $type || ( false === strpos( $type, 'gravity' ) && false === strpos( $type, 'gform' ) ) ) {
			return false;
		}

		$settings = Cast::map( $element['settings'] ?? null );

		foreach ( array( 'form_id', 'formId', 'form', 'id' ) as $key ) {
			if ( isset( $settings[ $key ] ) && Cast::string( $settings[ $key ] ) === (string) $form_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param Structure                  $structure
	 * @param array<string, mixed>       $row
	 * @param array<string|int, string>  $meta
	 * @param list<array<string, mixed>> $notes
	 * @return array<string, mixed>
	 */
	private function entry( array $structure, array $row, array $meta, array $notes ): array {
		list( $data, $files ) = $this->read( $structure, $meta, true );

		if ( '1' === Cast::string( $row['is_starred'] ?? null ) ) {
			$data[ self::STARRED_FIELD ] = '1';
		}
		if ( $notes ) {
			$data[ self::NOTES_FIELD ] = $this->notes_text( $notes );
		}
		if ( '' !== Cast::string( $row['payment_status'] ?? '' ) ) {
			$data[ self::PAYMENT_FIELD ] = $this->payment_text( $row );
		}

		$status = Cast::string( $row['status'] ?? null );
		$raw    = array(
			'entry' => $row,
			'meta'  => (object) $meta,
			'notes' => $notes,
		);

		return array(
			'source_ref'   => (string) Cast::int( $row['id'] ?? null ),
			'submitted_at' => $this->date( $row['date_created'] ?? null ),
			'data'         => $data,
			'raw'          => $this->fit( $structure, $data, $raw ),
			'status'       => '' === $status || 'active' === $status ? 'complete' : $status,
			'ip'           => $this->ip( $row['ip'] ?? null ),
			'files'        => $files,
		);
	}

	/**
	 * @param Structure $structure
	 * @param Draft     $draft
	 * @return array<string, mixed>
	 */
	private function draft_entry( array $structure, array $draft ): array {
		list( $data ) = $this->read( $structure, $draft['meta'], false );

		return array(
			'source_ref'   => (string) $draft['ref'],
			'submitted_at' => $this->date( $draft['row']['date_created'] ?? null ),
			'data'         => $data,
			'raw'          => $this->fit(
				$structure,
				$data,
				array(
					'draft'      => $draft['row'],
					'submission' => $draft['submission'],
				)
			),
			'status'       => 'draft',
			'ip'           => $this->ip( $draft['row']['ip'] ?? null ),
			'files'        => array(),
		);
	}

	/**
	 * @param mixed $value Stored address.
	 */
	private function ip( $value ): ?string {
		$ip = Cast::string( $value );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null;
	}

	/**
	 * The mapped fields of an entry, and the files it holds.
	 *
	 * @param Structure                 $structure
	 * @param array<string|int, string> $meta
	 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
	 */
	private function read( array $structure, array $meta, bool $with_files ): array {
		$groups = $this->group( $meta );
		$data   = array();
		$files  = array();

		foreach ( $structure['map'] as $field_id => $target ) {
			if ( empty( $groups[ $field_id ] ) ) {
				continue;
			}

			if ( 'file' === $target['target'] ) {
				if ( $with_files ) {
					$files = array_merge( $files, $this->file_refs( $target['name'], $groups[ $field_id ][''] ?? '' ) );
				}
				continue;
			}

			$value = $this->value( $target, $groups[ $field_id ] );
			if ( null !== $value ) {
				$data[ $target['name'] ] = $value;
			}
		}

		return array( $data, $files );
	}

	/**
	 * Meta keys "3" and "3.2" regrouped by field: field id => suffix => value.
	 *
	 * @param array<string|int, string> $meta
	 * @return array<int, array<string, string>>
	 */
	private function group( array $meta ): array {
		$groups = array();

		foreach ( $meta as $key => $value ) {
			if ( preg_match( '/^(\d+)(?:\.(.+))?$/', (string) $key, $match ) ) {
				$groups[ (int) $match[1] ][ $match[2] ?? '' ] = $value;
			}
		}

		return $groups;
	}

	/**
	 * Keeps the original meta in the archive unless the response would be too large for the service;
	 * then only the keys that the mapped fields already hold in full are left out.
	 *
	 * @param Structure            $structure
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private function fit( array $structure, array $data, array $raw ): array {
		$original = $raw['meta'] ?? null;

		if ( strlen( (string) wp_json_encode( array( $data, $raw ) ) ) <= self::MAX_BYTES || ! is_object( $original ) ) {
			return $raw;
		}

		$covered = array();
		foreach ( $structure['map'] as $field_id => $target ) {
			if ( 'file' !== $target['target'] ) {
				$covered[ $field_id ] = true;
			}
		}

		$kept = array();
		$left = array();
		foreach ( get_object_vars( $original ) as $key => $value ) {
			if ( preg_match( '/^(\d+)(?:\.|$)/', (string) $key, $match ) && isset( $covered[ (int) $match[1] ] ) ) {
				$left[] = (string) $key;
				continue;
			}
			$kept[ $key ] = $value;
		}

		$raw['meta']         = (object) $kept;
		$raw['meta_in_data'] = $left;

		return $raw;
	}

	/**
	 * @param Target                $target
	 * @param array<string, string> $parts
	 * @return string|array<int|string, string>|null
	 */
	private function value( array $target, array $parts ) {
		uksort(
			$parts,
			function ( $a, $b ) {
				return (float) $a <=> (float) $b;
			}
		);

		switch ( $target['gf'] ) {
			case 'name':
				return $this->joined( $parts, ' ' );
			case 'address':
				$address = array();
				foreach ( self::ADDRESS_PARTS as $suffix => $key ) {
					if ( '' !== ( $parts[ $suffix ] ?? '' ) ) {
						$address[ $key ] = $parts[ $suffix ];
					}
				}

				return array() !== $address ? $address : null;
			case 'checkbox':
				$values = array();
				foreach ( $parts as $raw ) {
					if ( '' !== $raw ) {
						$values[] = $this->label_of( $target, $raw );
					}
				}

				return array() !== $values ? $values : null;
			case 'multiselect':
				$values = array_map(
					function ( string $raw ) use ( $target ): string {
						return $this->label_of( $target, $raw );
					},
					$this->items( $parts[''] ?? '' )
				);

				return array() !== $values ? $values : null;
			case 'consent':
				return '' !== ( $parts['1'] ?? '' ) ? array( $target['consent'] ) : null;
			case 'select':
			case 'radio':
				return '' !== ( $parts[''] ?? '' ) ? $this->label_of( $target, $parts[''] ) : null;
			case 'list':
			case 'repeater':
				return $this->flat_text( $parts[''] ?? '' );
			case 'likert':
				return $this->likert( $target, $parts );
			case 'rank':
				return $this->joined(
					array_map(
						function ( string $raw ) use ( $target ): string {
							return $this->label_of( $target, $raw );
						},
						$this->items( $parts[''] ?? '', true )
					),
					', '
				);
			default:
				return $this->joined( 'email' === $target['target'] ? array_intersect_key( $parts, array( '' => true ) ) : $parts, ', ' );
		}
	}

	/**
	 * @param array<string|int, string> $parts
	 */
	private function joined( array $parts, string $glue ): ?string {
		$values = array_filter(
			$parts,
			function ( string $part ): bool {
				return '' !== $part;
			}
		);

		return array() !== $values ? implode( $glue, $values ) : null;
	}

	/**
	 * @param Target                $target
	 * @param array<string, string> $parts
	 */
	private function likert( array $target, array $parts ): ?string {
		if ( array() === $target['rows'] ) {
			return '' !== ( $parts[''] ?? '' ) ? $this->label_of( $target, $parts[''] ) : null;
		}

		$lines = array();
		foreach ( $parts as $suffix => $raw ) {
			if ( '' !== $raw ) {
				$row     = $target['rows'][ $suffix ] ?? (string) $suffix;
				$lines[] = ( '' === $row ? '' : $row . ': ' ) . $this->label_of( $target, $raw );
			}
		}

		return array() !== $lines ? implode( "\n", $lines ) : null;
	}

	/**
	 * The stored value of a choice shown as its label, when the field has that choice.
	 *
	 * @param Target $target
	 */
	private function label_of( array $target, string $raw ): string {
		return $target['choices'][ $raw ] ?? $raw;
	}

	/**
	 * Values of a multiple choice stored as JSON, or as comma separated text by older versions.
	 *
	 * @return list<string>
	 */
	private function items( string $raw, bool $csv = false ): array {
		if ( '' === $raw ) {
			return array();
		}

		$list = null;
		if ( ! $csv && '[' === $raw[0] ) {
			$list = json_decode( $raw, true );
		}
		if ( ! is_array( $list ) ) {
			$list = explode( ',', $raw );
		}

		return $this->strings( $list );
	}

	/**
	 * @param array<mixed> $values
	 * @return list<string>
	 */
	private function strings( array $values ): array {
		$strings = array();

		foreach ( $values as $value ) {
			$string = Cast::string( $value );

			if ( '' !== $string ) {
				$strings[] = $string;
			}
		}

		return $strings;
	}

	/**
	 * A serialized list or repeater as readable lines; null when no cell holds anything.
	 */
	private function flat_text( string $raw ): ?string {
		$tree  = $this->unserialize( $raw );
		$lines = array();

		if ( ! is_array( $tree ) ) {
			return '' === $raw ? null : $raw;
		}

		foreach ( $tree as $row ) {
			$line = $this->row_text( $row );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		return array() !== $lines ? implode( "\n", $lines ) : null;
	}

	/**
	 * @param mixed $row One row of a list field.
	 */
	private function row_text( $row ): string {
		if ( ! is_array( $row ) ) {
			return Cast::string( $row );
		}

		$cells = array();
		foreach ( $row as $key => $cell ) {
			$text = is_array( $cell ) ? $this->row_text( $cell ) : Cast::string( $cell );
			if ( '' !== $text ) {
				$label   = is_int( $key ) ? '' : $key;
				$cells[] = '' === $label ? $text : $label . ': ' . $text;
			}
		}

		return implode( ' | ', $cells );
	}

	/**
	 * @return list<array{field: string, attachment: int, path: ?string, name: string}>
	 */
	private function file_refs( string $field, string $raw ): array {
		$refs = array();

		foreach ( $this->file_urls( $raw ) as $position => $url ) {
			$refs[] = array(
				'field'      => $field,
				'attachment' => $position + 1,
				'path'       => $this->file_path( $url ),
				'name'       => rawurldecode( wp_basename( (string) strtok( $url, '?' ) ) ),
			);
		}

		return $refs;
	}

	private function file_path( string $url ): ?string {
		$uploads  = wp_upload_dir();
		$bare     = (string) preg_replace( '#^https?:#i', '', $url );
		$base     = (string) preg_replace( '#^https?:#i', '', $uploads['baseurl'] );
		$relative = null;

		if ( 0 === strpos( $bare, $base ) ) {
			$relative = (string) substr( $bare, strlen( $base ) );
		} elseif ( preg_match( '#/wp-content/uploads/(.*)$#', $bare, $match ) ) {
			$relative = '/' . $match[1];
		}

		if ( null === $relative ) {
			return null;
		}

		$relative = rawurldecode( (string) strtok( $relative, '?#' ) );

		return false !== strpos( $relative, '..' ) ? null : rtrim( $uploads['basedir'], '/' ) . '/' . ltrim( $relative, '/' );
	}

	/**
	 * Raw files listed by an entry, in the order the entry stores them.
	 *
	 * @return list<string>
	 */
	private function file_urls( string $raw ): array {
		$list = '' !== $raw && '[' === $raw[0] ? json_decode( $raw, true ) : array( $raw );

		return $this->strings( is_array( $list ) ? $list : array( $raw ) );
	}

	/**
	 * @param array<string, mixed>       $field
	 * @param array<string, list<mixed>> $notes
	 * @param array<string, bool>        $used
	 * @param array<int, Target>         $map
	 * @return array<string, mixed>|null
	 */
	private function convert( array $field, array &$notes, array &$used, array &$map ): ?array {
		$type  = Cast::string( $field['type'] ?? '' );
		$gf    = in_array( $type, self::INPUT_TYPED, true ) && ! empty( $field['inputType'] ) ? Cast::string( $field['inputType'] ) : $type;
		$label = $this->field_label( $field );
		$id    = Cast::int( $field['id'] ?? 0 );

		if ( in_array( $type, self::SKIPPED, true ) ) {
			return null;
		}

		if ( 'section' === $type || 'html' === $type ) {
			return $this->layout( $field, $label );
		}

		$name   = $this->name( $field, $label, $used );
		$hidden = $this->conditional( $field );
		$base   = array(
			'label'    => $label,
			'name'     => $name,
			'required' => ! empty( $field['isRequired'] ) && ! $hidden,
		);

		if ( $hidden ) {
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'Shown to everyone: its display condition is not taken over, and it is no longer required.', 'awesomeforms' ),
			);
		}

		$choices = $this->choices( $field );
		$target  = $this->target( $gf, $type, $choices );

		$converted = array_merge( $base, array( 'type' => $target['type'] ) );
		$option    = '';

		if ( in_array( $target['type'], array( 'radio', 'checkbox', 'select' ), true ) ) {
			$converted['options'] = array_values( array_unique( array_values( $choices['labels'] ) ) );
		}

		if ( 'consent' === $gf ) {
			$option               = Cast::filled( $this->text( $field['checkboxLabel'] ?? '' ), $label );
			$converted['options'] = array( $option );
		}

		$this->note( $notes, $label, $target );

		$map[ $id ] = array(
			'name'    => $name,
			'gf'      => $target['gf'],
			'target'  => $target['type'],
			'choices' => in_array( $type, self::PRICING, true ) ? array() : $choices['map'],
			'rows'    => $this->rows( $field ),
			'consent' => $option,
		);

		return $converted;
	}

	/**
	 * @param Choices $choices
	 * @return Kind
	 */
	private function target( string $gf, string $type, array $choices ): array {
		$pricing = in_array( $type, self::PRICING, true );

		if ( $pricing || in_array( $gf, self::TEXTUAL, true ) ) {
			return array(
				'type'     => 'text',
				'gf'       => in_array( $gf, array( 'name', 'rank' ), true ) ? $gf : 'text',
				'degraded' => true,
			);
		}

		if ( 'consent' === $gf ) {
			return array(
				'type'     => 'checkbox',
				'gf'       => 'consent',
				'degraded' => false,
			);
		}

		if ( isset( self::SAME[ $gf ] ) ) {
			$same = self::SAME[ $gf ];

			if ( in_array( $same, array( 'radio', 'checkbox', 'select' ), true ) && ! $choices['labels'] ) {
				return array(
					'type'     => 'text',
					'gf'       => 'text',
					'degraded' => true,
				);
			}

			return array(
				'type'     => $same,
				'gf'       => $gf,
				'degraded' => false,
			);
		}

		return array(
			'type'     => 'textarea',
			'gf'       => in_array( $gf, array( 'list', 'repeater', 'likert' ), true ) ? $gf : 'text',
			'degraded' => true,
		);
	}

	/**
	 * @param array<string, list<mixed>> $notes
	 * @param Kind                       $target
	 */
	private function note( array &$notes, string $label, array $target ): void {
		if ( ! $target['degraded'] ) {
			if ( ! in_array( $label, $notes['kept'], true ) ) {
				$notes['kept'][] = $label;
			}

			return;
		}

		$notes['degraded'][] = array(
			'field' => $label,
			'how'   => 'name' === $target['gf']
				? __( 'First and last name are joined in a single text field.', 'awesomeforms' )
				: __( 'Kept as a text field.', 'awesomeforms' ),
		);
	}

	/**
	 * @param array<string, mixed> $field
	 * @return array<string, mixed>|null
	 */
	private function layout( array $field, string $label ): ?array {
		$content = $this->text( $field['content'] ?? ( $field['description'] ?? '' ) );
		$title   = 'section' === Cast::string( $field['type'] ?? '' ) ? $label : '';

		if ( '' === $title && '' === $content ) {
			return null;
		}

		$settings = array();
		if ( '' !== $title ) {
			$settings['title'] = mb_substr( $title, 0, 500 );
		}
		if ( '' !== $content ) {
			$settings['content'] = mb_substr( $content, 0, 5000 );
		}

		return array(
			'type'     => 'heading',
			'label'    => mb_substr( '' !== $title ? $title : $content, 0, 120 ),
			'name'     => 'section_' . Cast::int( $field['id'] ?? 0 ),
			'settings' => $settings,
		);
	}

	/**
	 * Choice value stored by the entries => label, and the labels in order.
	 *
	 * @param array<string, mixed> $field
	 * @return Choices
	 */
	private function choices( array $field ): array {
		$map    = array();
		$labels = array();

		foreach ( Cast::array( $field['choices'] ?? null ) as $choice ) {
			if ( ! is_array( $choice ) ) {
				continue;
			}

			$choice = Cast::map( $choice );
			$text   = $this->text( $choice['text'] ?? '' );
			$value  = Cast::string( $choice['value'] ?? $text );

			if ( '' === $text || ! empty( $choice['isOtherChoice'] ) ) {
				continue;
			}

			$map[ $value ] = mb_substr( $text, 0, 500 );
			$labels[]      = mb_substr( $text, 0, 500 );
		}

		return array(
			'map'    => $map,
			'labels' => $labels,
		);
	}

	/**
	 * Row labels of a multi-row Likert field, by input suffix.
	 *
	 * @param array<string, mixed> $field
	 * @return array<string, string>
	 */
	private function rows( array $field ): array {
		$rows = array();

		if ( 'likert' === ( $field['inputType'] ?? '' ) || 'likert' === ( $field['type'] ?? '' ) ) {
			foreach ( Cast::array( $field['inputs'] ?? null ) as $input ) {
				if ( ! is_array( $input ) ) {
					continue;
				}

				$input = Cast::map( $input );

				if ( isset( $input['id'], $input['label'] ) && preg_match( '/\.(.+)$/', Cast::string( $input['id'] ), $match ) ) {
					$rows[ $match[1] ] = $this->text( $input['label'] );
				}
			}
		}

		return $rows;
	}

	/**
	 * Counted straight from the source tables, independently of the conversion above.
	 *
	 * @param array<int, Target> $map
	 * @return array{responses: int, files: int, fields: array<string, int>}
	 */
	private function expected( int $form_id, array $map, int $payments ): array {
		$fields = array();
		$files  = 0;
		$drafts = $this->drafts( $form_id );

		foreach ( $map as $field_id => $target ) {
			$rows = Cast::rows(
				$this->db->get_results(
					$this->db->prepare(
						"SELECT entry_id, meta_key, meta_value FROM {$this->db->prefix}gf_entry_meta WHERE form_id = %d AND (meta_key = %s OR meta_key LIKE %s) AND meta_value <> ''",
						$form_id,
						(string) $field_id,
						$this->db->esc_like( $field_id . '.' ) . '%'
					),
					ARRAY_A
				)
			);

			if ( 'file' === $target['target'] ) {
				foreach ( $rows as $row ) {
					if ( Cast::string( $row['meta_key'] ?? null ) === (string) $field_id ) {
						$files += count( $this->file_urls( Cast::string( $row['meta_value'] ?? null ) ) );
					}
				}
				continue;
			}

			$filled = array();
			foreach ( $rows as $row ) {
				if ( $this->filled_part( $target, Cast::string( $row['meta_key'] ?? null ), Cast::string( $row['meta_value'] ?? null ), $field_id ) ) {
					$filled[ Cast::int( $row['entry_id'] ?? null ) ] = true;
				}
			}

			$count = count( $filled );
			foreach ( $drafts as $draft ) {
				foreach ( $draft['meta'] as $key => $value ) {
					if ( $this->filled_part( $target, (string) $key, $value, $field_id ) ) {
						++$count;
						break;
					}
				}
			}

			if ( $count > 0 ) {
				$fields[ $target['name'] ] = $count;
			}
		}

		$starred = Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}gf_entry WHERE form_id = %d AND is_starred = 1", $form_id ) ) );
		$noted   = Cast::int(
			$this->db->get_var(
				$this->db->prepare(
					"SELECT COUNT(DISTINCT n.entry_id) FROM {$this->db->prefix}gf_entry_notes n WHERE n.entry_id IN (SELECT id FROM {$this->db->prefix}gf_entry WHERE form_id = %d)",
					$form_id
				)
			)
		);

		foreach ( array(
			self::STARRED_FIELD => $starred,
			self::NOTES_FIELD   => $noted,
			self::PAYMENT_FIELD => $payments,
		) as $name => $count ) {
			if ( $count > 0 ) {
				$fields[ $name ] = $count;
			}
		}

		return array(
			'responses' => $this->entry_count( $form_id ) + count( $drafts ),
			'files'     => $files,
			'fields'    => $fields,
		);
	}

	public function entry_count( int $form_id ): int {
		return Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}gf_entry WHERE form_id = %d", $form_id ) ) );
	}

	/**
	 * Whether a stored meta value holds something for the field it belongs to.
	 *
	 * @param Target $target
	 */
	private function filled_part( array $target, string $key, string $raw, int $field_id ): bool {
		$suffix = (string) $field_id === $key ? '' : (string) substr( $key, strlen( (string) $field_id ) + 1 );

		if ( '' === $raw || ( (string) $field_id !== $key && 0 !== strpos( $key, $field_id . '.' ) ) ) {
			return false;
		}

		switch ( $target['gf'] ) {
			case 'consent':
				return '1' === $suffix;
			case 'address':
				return isset( self::ADDRESS_PARTS[ $suffix ] );
			case 'multiselect':
				return array() !== $this->items( $raw );
			case 'list':
			case 'repeater':
				$tree = $this->unserialize( $raw );

				return is_array( $tree ) ? $this->any_cell( $tree ) : true;
			case 'rank':
				return array() !== $this->items( $raw, true );
			case 'likert':
				return array() !== $target['rows'] ? true : '' === $suffix;
			case 'select':
			case 'radio':
				return '' === $suffix;
			default:
				return 'email' === $target['target'] ? '' === $suffix : true;
		}
	}

	/**
	 * @param array<mixed> $tree
	 */
	private function any_cell( array $tree ): bool {
		foreach ( $tree as $cell ) {
			if ( is_array( $cell ) ? $this->any_cell( $cell ) : '' !== Cast::string( $cell ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function display_meta( int $form_id ): array {
		$raw  = Cast::string( $this->db->get_var( $this->db->prepare( "SELECT display_meta FROM {$this->db->prefix}gf_form_meta WHERE form_id = %d", $form_id ) ) );
		$meta = json_decode( $raw, true );

		return Cast::map( is_array( $meta ) ? $meta : $this->unserialize( $raw ) );
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, array<string, string>>
	 */
	private function metas( array $ids ): array {
		$rows = Cast::rows(
			$this->db->get_results(
				"SELECT entry_id, meta_key, meta_value FROM {$this->db->prefix}gf_entry_meta WHERE entry_id IN (" . implode( ',', $ids ) . ') ORDER BY id',
				ARRAY_A
			)
		);
		$by   = array();

		foreach ( $rows as $row ) {
			$by[ Cast::int( $row['entry_id'] ?? null ) ][ Cast::string( $row['meta_key'] ?? null ) ] = Cast::string( $row['meta_value'] ?? null );
		}

		return $by;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function notes( array $ids ): array {
		$by = array();

		foreach ( Cast::rows( $this->db->get_results( "SELECT * FROM {$this->db->prefix}gf_entry_notes WHERE entry_id IN (" . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ) ) as $row ) {
			$by[ Cast::int( $row['entry_id'] ?? null ) ][] = $row;
		}

		return $by;
	}

	/**
	 * @param list<array<string, mixed>> $notes
	 */
	private function notes_text( array $notes ): string {
		return implode(
			"\n",
			array_map(
				function ( array $note ): string {
					return trim( sprintf( '[%s] %s: %s', Cast::string( $note['date_created'] ?? null ), Cast::string( $note['user_name'] ?? null ), Cast::string( $note['value'] ?? null ) ) );
				},
				$notes
			)
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function payment_text( array $row ): string {
		$amount = Cast::string( $row['payment_amount'] ?? '' );

		return implode(
			' | ',
			array_filter(
				array(
					Cast::string( $row['payment_status'] ?? null ),
					'' !== $amount ? $amount . ' ' . Cast::string( $row['currency'] ?? null ) : '',
					Cast::string( $row['payment_method'] ?? '' ),
					Cast::string( $row['transaction_id'] ?? '' ),
					Cast::string( $row['payment_date'] ?? '' ),
				),
				function ( string $part ): bool {
					return '' !== $part;
				}
			)
		);
	}

	private function count_payments( int $form_id ): int {
		return Cast::int(
			$this->db->get_var(
				$this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}gf_entry WHERE form_id = %d AND payment_status IS NOT NULL AND payment_status <> ''", $form_id )
			)
		);
	}

	/**
	 * Spam, trashed and unfinished entries are imported with their source status; the report says how many.
	 *
	 * @param array<string, list<mixed>> $notes
	 */
	private function status_notes( int $form_id, array &$notes ): void {
		$counts = Cast::rows(
			$this->db->get_results(
				$this->db->prepare( "SELECT status, COUNT(*) AS total FROM {$this->db->prefix}gf_entry WHERE form_id = %d AND status <> 'active' GROUP BY status", $form_id ),
				ARRAY_A
			)
		);

		foreach ( $counts as $row ) {
			$notes['degraded'][] = array(
				'field' => __( 'Entries that are not active', 'awesomeforms' ),
				/* translators: 1: number of entries, 2: Gravity Forms status. */
				'how'   => sprintf( __( '%1$d entries have the source status "%2$s": they are imported too, with that status.', 'awesomeforms' ), Cast::int( $row['total'] ?? null ), Cast::string( $row['status'] ?? null ) ),
			);
		}

		$drafts = $this->draft_count( $form_id );
		if ( $drafts > 0 ) {
			$notes['degraded'][] = array(
				'field' => __( 'Saved drafts', 'awesomeforms' ),
				/* translators: %d: number of drafts. */
				'how'   => sprintf( __( '%d drafts saved with "Save and Continue" are imported with the status "draft"; the files they hold stay in the original data.', 'awesomeforms' ), $drafts ),
			);
		}
	}

	private function has_table( string $name ): bool {
		$table = $this->db->prefix . $name;

		return $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	private function draft_count( int $form_id ): int {
		if ( ! $this->has_table( 'gf_draft_submissions' ) ) {
			return 0;
		}

		return Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}gf_draft_submissions WHERE form_id = %d", $form_id ) ) );
	}

	/**
	 * Saved drafts of a form by increasing reference. A draft has no numeric id: its reference is derived
	 * from its uuid, above every entry id, so the import cursor keeps working and a rerun finds the same one.
	 *
	 * @return list<Draft>
	 */
	private function drafts( int $form_id ): array {
		if ( isset( $this->drafts[ $form_id ] ) ) {
			return $this->drafts[ $form_id ];
		}

		$drafts = array();
		$taken  = array();

		if ( $this->has_table( 'gf_draft_submissions' ) ) {
			$rows = Cast::rows(
				$this->db->get_results(
					$this->db->prepare( "SELECT * FROM {$this->db->prefix}gf_draft_submissions WHERE form_id = %d ORDER BY uuid", $form_id ),
					ARRAY_A
				)
			);

			foreach ( $rows as $row ) {
				$ref = self::DRAFT_BASE + (int) hexdec( substr( md5( Cast::string( $row['uuid'] ?? null ) ), 0, 11 ) );
				while ( isset( $taken[ $ref ] ) ) {
					++$ref;
				}
				$taken[ $ref ] = true;

				$encoded    = Cast::string( $row['submission'] ?? null );
				$submission = json_decode( $encoded, true );
				$submission = is_array( $submission ) ? $submission : $this->unserialize( $encoded );
				$submission = is_array( $submission ) ? Cast::map( $submission ) : array( 'unreadable' => $encoded );

				$drafts[] = array(
					'ref'        => $ref,
					'row'        => $row,
					'submission' => $submission,
					'meta'       => $this->draft_meta( $submission ),
				);
			}
		}

		usort(
			$drafts,
			function ( $a, $b ) {
				return $a['ref'] <=> $b['ref'];
			}
		);

		$this->drafts[ $form_id ] = $drafts;

		return $drafts;
	}

	/**
	 * Field values of a draft keyed like entry meta ("3", "3.2").
	 *
	 * @param array<string, mixed> $submission
	 * @return array<string, string>
	 */
	private function draft_meta( array $submission ): array {
		$meta = array();

		if ( is_array( $submission['partial_entry'] ?? null ) ) {
			foreach ( $submission['partial_entry'] as $key => $value ) {
				if ( preg_match( '/^\d+(\.\d+)?$/', (string) $key ) && is_scalar( $value ) ) {
					$meta[ (string) $key ] = (string) $value;
				}
			}

			return $meta;
		}

		foreach ( Cast::array( $submission['submitted_values'] ?? null ) as $key => $value ) {
			if ( preg_match( '/^input_(\d+)(?:_(\d+))?$/', (string) $key, $match ) && is_scalar( $value ) ) {
				$meta[ $match[1] . ( isset( $match[2] ) ? '.' . $match[2] : '' ) ] = (string) $value;
			}
		}

		return $meta;
	}

	/**
	 * @param mixed $value Stored date, UTC.
	 */
	private function date( $value ): string {
		return gmdate( 'c', (int) strtotime( Cast::string( $value ) . ' UTC' ) );
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function conditional( array $field ): bool {
		$logic = $field['conditionalLogic'] ?? null;

		return is_array( $logic ) && ! empty( $logic['rules'] ) && Cast::bool( $logic['enabled'] ?? true );
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function field_label( array $field ): string {
		$label = $this->text( $field['label'] ?? '' );
		$label = '' === $label ? $this->text( $field['adminLabel'] ?? '' ) : $label;

		return '' === $label ? 'Field ' . Cast::int( $field['id'] ?? 0 ) : mb_substr( $label, 0, 500 );
	}

	/**
	 * @param array<string, mixed> $field
	 * @param array<string, bool>  $used
	 */
	private function name( array $field, string $label, array &$used ): string {
		$id   = Cast::int( $field['id'] ?? 0 );
		$slug = trim( (string) preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', '_', mb_strtolower( $label ) ), '_' );
		$name = mb_substr( '' === $slug ? 'field' : $slug, 0, 40 ) . '_' . $id;

		while ( isset( $used[ $name ] ) ) {
			$name .= '_';
		}
		$used[ $name ] = true;

		return $name;
	}

	/**
	 * @param mixed $value Raw text, possibly HTML.
	 */
	private function text( $value ): string {
		$value = html_entity_decode( wp_strip_all_tags( stripslashes( Cast::string( $value ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	private function blank_to_null( string $value ): ?string {
		return '' === $value ? null : $value;
	}

	/**
	 * @param mixed $value Stored value, serialized or not.
	 * @return mixed
	 */
	private function unserialize( $value ) {
		return is_string( $value ) ? maybe_unserialize( $value ) : $value;
	}
}
