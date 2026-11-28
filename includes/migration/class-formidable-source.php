<?php
/**
 * Reads Formidable Forms tables without ever writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

/**
 * @phpstan-type Notes array<string, list<mixed>>
 * @phpstan-type Page array{title: string|null, fields: list<array<string, mixed>>, repeat_conditions?: array<string, mixed>}
 * @phpstan-type FieldMap array<int, array{name: string, type: string, target: string, child: int|null}>
 * @phpstan-type Kid array{id: int, form_id: int, parent_field: int, metas: array<int, string>}
 * @phpstan-type Group array{id: int, rows: list<array<string, mixed>>, kids: list<Kid>}
 * @phpstan-type Structure array{source_ref: string, title: string, description: ?string, pages: list<Page>, expected: array<string, mixed>, notes: array<string, mixed>, map: FieldMap}
 */
class Formidable_Source implements Source {

	const SOURCE = 'formidable';

	const PAYMENT_FIELD = 'paiement';

	const USER_FIELD = 'utilisateur_wordpress';

	/**
	 * Formidable type => AwesomeFor.ms type, for fields taken over as is.
	 *
	 * @var array<string, string>
	 */
	const SAME = array(
		'text'     => 'text',
		'email'    => 'email',
		'phone'    => 'phone',
		'url'      => 'url',
		'number'   => 'number',
		'textarea' => 'textarea',
		'radio'    => 'radio',
		'checkbox' => 'checkbox',
		'select'   => 'select',
		'date'     => 'date',
		'file'     => 'file',
		'address'  => 'address',
		'star'     => 'rating',
		'hidden'   => 'hidden',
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
	 * @var array<int, array<int, Group>>
	 */
	private $orphans = array();

	/**
	 * @param \wpdb|null $db Database to read, the site's by default.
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
		return 'Formidable';
	}

	public function needle(): string {
		return 'formidable';
	}

	public function replace_in_content( string $content, int $form_id, string $replacement ): string {
		return self::replace_markup( $content, $form_id, $this->form_key( $form_id ), $replacement );
	}

	public function replace_in_layout( string $layout, int $form_id, string $replacement ): string {
		if ( false === strpos( $layout, 'formidable' ) ) {
			return $layout;
		}

		return Switchover::replace_widgets(
			$layout,
			function ( array $element ) use ( $form_id ): bool {
				$settings = Cast::map( $element['settings'] ?? null );

				return 'formidable' === ( $element['widgetType'] ?? '' ) && Cast::string( $settings['form_id'] ?? null ) === (string) $form_id;
			},
			$replacement,
			array( 'form_id', 'title', 'description', 'minimize' )
		);
	}

	/**
	 * Formidable shortcodes (by id or key) and Formidable blocks become $replacement.
	 */
	public static function replace_markup( string $content, int $form_id, string $form_key, string $replacement ): string {
		$ids = array( (string) $form_id );
		if ( '' !== $form_key ) {
			$ids[] = preg_quote( $form_key, '/' );
		}
		$id = '(?:' . implode( '|', $ids ) . ')';

		$content = (string) preg_replace( '/\[formidable\b[^\]]*?\bid=(["\']?)' . $id . '\1(?=[\s\]\/])[^\]]*\]/i', $replacement, $content );

		return (string) preg_replace( '/<!--\s+wp:formidable\/simple-form\s+(\{[^}]*"formId"\s*:\s*"?' . $id . '"?[^}]*\})\s+\/-->/', '<!-- wp:shortcode -->' . $replacement . '<!-- /wp:shortcode -->', $content );
	}

	private function form_key( int $form_id ): string {
		return Cast::string( $this->db->get_var( $this->db->prepare( "SELECT form_key FROM {$this->db->prefix}frm_forms WHERE id = %d", $form_id ) ) );
	}

	public function available(): bool {
		$table = $this->db->prefix . 'frm_items';

		return $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Top-level forms with their number of entries; repeater sub-forms come along with their parent.
	 *
	 * @return list<array{id: int, name: string, entries: int}>
	 */
	public function forms(): array {
		$rows = $this->db->get_results(
			"SELECT f.id, f.name, (SELECT COUNT(*) FROM {$this->db->prefix}frm_items i WHERE i.form_id = f.id) AS entries
			FROM {$this->db->prefix}frm_forms f
			WHERE f.parent_form_id = 0 AND f.is_template = 0 AND f.status IN ('published', 'draft')
			ORDER BY f.id",
			ARRAY_A
		);

		return array_map(
			function ( array $row ): array {
				$id = Cast::int( $row['id'] ?? null );

				return array(
					'id'      => $id,
					'name'    => $this->text( $row['name'] ?? null ),
					'entries' => Cast::int( $row['entries'] ?? null ) + $this->orphan_count( $id ),
				);
			},
			Cast::rows( $rows )
		);
	}

	public function site_ref(): string {
		return Cast::string( wp_parse_url( home_url(), PHP_URL_HOST ) ) . ':';
	}

	/**
	 * The form as AwesomeFor.ms pages, the source counts to reconcile against, and the report notes.
	 *
	 * @return Structure
	 */
	public function structure( int $form_id ): array {
		if ( isset( $this->structures[ $form_id ] ) ) {
			return $this->structures[ $form_id ];
		}

		$form   = Cast::map( $this->db->get_row( $this->db->prepare( "SELECT * FROM {$this->db->prefix}frm_forms WHERE id = %d", $form_id ), ARRAY_A ) );
		$fields = $this->fields( $form_id );
		$notes  = array(
			'kept'     => array(),
			'degraded' => array(),
			'dropped'  => array(),
		);
		$pages  = array();
		$page   = array(
			'title'  => null,
			'fields' => array(),
		);
		$map    = array();

		foreach ( $fields as $field ) {
			$type    = Cast::string( $field['type'] ?? null );
			$options = Cast::map( $field['options'] ?? null );

			if ( 'break' === $type ) {
				if ( $page['fields'] ) {
					$pages[] = $page;
				}
				$page = array(
					'title'  => $this->field_label( $field ),
					'fields' => array(),
				);
				continue;
			}

			if ( 'divider' === $type && ! empty( $options['form_select'] ) && ! empty( $options['repeat'] ) ) {
				if ( $page['fields'] ) {
					$pages[] = $page;
				}
				$child   = Cast::int( $options['form_select'] );
				$pages[] = array(
					'title'             => $this->field_label( $field ),
					'repeat_conditions' => array(
						'enabled' => true,
						'type'    => 'manual',
						'min'     => 1,
						'max'     => 10,
					),
					'fields'            => $this->child_fields( $child, $field, $map, $notes ),
				);
				$page    = array(
					'title'  => null,
					'fields' => array(),
				);
				continue;
			}

			$converted = $this->convert( $field, $notes );

			if ( null !== $converted ) {
				$page['fields'][]                         = $converted;
				$map[ Cast::int( $field['id'] ?? null ) ] = array(
					'name'   => Cast::string( $converted['name'] ?? null ),
					'type'   => $type,
					'target' => Cast::string( $converted['type'] ?? null ),
					'child'  => null,
				);
			}
		}

		if ( $this->has_payments( $form_id ) ) {
			$page['fields'][]    = array(
				'type'  => 'hidden',
				'label' => __( 'Online payment (imported)', 'awesomeforms' ),
				'name'  => self::PAYMENT_FIELD,
			);
			$notes['degraded'][] = array(
				'field' => __( 'Online payment', 'awesomeforms' ),
				'how'   => __( 'The amount, status and date of each payment are kept in a hidden field; the form no longer takes payments.', 'awesomeforms' ),
			);
		}

		if ( $page['fields'] || ! $pages ) {
			$pages[] = $page;
		}

		$description = $this->text( $form['description'] ?? '' );
		$structure   = array(
			'source_ref'  => $this->site_ref() . $form_id,
			'title'       => Cast::filled( $this->text( $form['name'] ?? '' ), __( 'Imported form', 'awesomeforms' ) ),
			'description' => '' === $description ? null : $description,
			'pages'       => $this->ensure_fields( $pages ),
			'expected'    => array(),
			'notes'       => $notes,
			'map'         => $map,
		);

		$orphans = $this->orphan_count( $form_id );
		if ( $orphans > 0 ) {
			$notes['degraded'][] = array(
				'field' => __( 'Incomplete submissions', 'awesomeforms' ),
				/* translators: %d: number of submissions. */
				'how'   => sprintf( __( '%d submissions have no main entry at the source, only their repeated rows: they are imported with the source status "incomplete".', 'awesomeforms' ), $orphans ),
			);
			$structure['notes']  = $notes;
		}

		$structure['expected']        = $this->expected( $form_id, $map );
		$this->structures[ $form_id ] = $structure;

		return $structure;
	}

	/**
	 * Entries after a given id, as import payloads keyed by AwesomeFor.ms field names.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries( int $form_id, int $after_id, int $limit ): array {
		$structure = $this->structure( $form_id );
		$items     = Cast::rows(
			$this->db->get_results(
				$this->db->prepare(
					"SELECT * FROM {$this->db->prefix}frm_items WHERE form_id = %d AND id > %d ORDER BY id LIMIT %d",
					$form_id,
					$after_id,
					$limit
				),
				ARRAY_A
			)
		);
		$orphans   = array();

		foreach ( $this->orphans( $form_id ) as $id => $group ) {
			if ( $id > $after_id && count( $orphans ) < $limit ) {
				$orphans[ $id ] = $group;
			}
		}

		$slots = $this->first_of( $items, $orphans, $limit );

		if ( ! $slots ) {
			return array();
		}

		$ids = array();
		foreach ( $slots as $slot ) {
			if ( null !== $slot['item'] ) {
				$ids[] = $slot['id'];
			}
		}

		$metas    = $ids ? $this->metas( $ids ) : array();
		$children = $ids ? $this->children( $ids ) : array();
		$payments = $ids ? $this->payments( $ids ) : array();
		$entries  = array();

		foreach ( $slots as $slot ) {
			$item = $slot['item'];

			if ( null === $item ) {
				if ( null !== $slot['orphan'] ) {
					$entries[] = $this->orphan_entry( $structure, $slot['orphan'] );
				}
				continue;
			}

			$id    = $slot['id'];
			$data  = array();
			$own   = $metas[ $id ] ?? array();
			$kids  = $children[ $id ] ?? array();
			$files = array();

			foreach ( $structure['map'] as $field_id => $target ) {
				if ( null !== $target['child'] ) {
					$this->child_values( $field_id, $target, $kids, $data, $files );
					continue;
				}
				if ( ! array_key_exists( $field_id, $own ) ) {
					continue;
				}
				if ( 'file' === $target['target'] ) {
					$files = array_merge( $files, $this->file_refs( $target['name'], $own[ $field_id ] ) );
					continue;
				}
				$data[ $target['name'] ] = $this->value( $target, $own[ $field_id ] );
			}

			if ( isset( $payments[ $id ] ) ) {
				$data[ self::PAYMENT_FIELD ] = $this->payment_text( $payments[ $id ] );
			}

			$entries[] = array(
				'source_ref'   => (string) $id,
				'submitted_at' => gmdate( 'c', Cast::int( strtotime( Cast::string( $item['created_at'] ?? null ) . ' UTC' ) ) ),
				'data'         => $data,
				'raw'          => array(
					'item'     => $item,
					'metas'    => $own,
					'children' => $kids,
					'payments' => $payments[ $id ] ?? array(),
				),
				'status'       => ! empty( $item['is_draft'] ) ? 'draft' : 'complete',
				'ip'           => $this->valid_ip( $item['ip'] ?? null ),
				'files'        => $files,
			);
		}

		return $entries;
	}

	/**
	 * Main entries and orphan groups merged in id order.
	 *
	 * @param list<array<string, mixed>> $items
	 * @param array<int, Group>          $orphans
	 * @return list<array{id: int, item: array<string, mixed>|null, orphan: Group|null}>
	 */
	private function first_of( array $items, array $orphans, int $limit ): array {
		$slots = array();

		foreach ( $items as $item ) {
			$slots[] = array(
				'id'     => Cast::int( $item['id'] ?? null ),
				'item'   => $item,
				'orphan' => null,
			);
		}

		foreach ( $orphans as $id => $group ) {
			$slots[] = array(
				'id'     => $id,
				'item'   => null,
				'orphan' => $group,
			);
		}

		usort(
			$slots,
			function ( array $a, array $b ): int {
				return $a['id'] - $b['id'];
			}
		);

		return array_slice( $slots, 0, $limit );
	}

	/**
	 * @param mixed $ip Raw address.
	 */
	private function valid_ip( $ip ): ?string {
		$ip = Cast::string( $ip );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null;
	}

	/**
	 * @param Structure $structure
	 * @param Group     $group
	 * @return array<string, mixed>
	 */
	private function orphan_entry( array $structure, array $group ): array {
		$data  = array();
		$files = array();

		foreach ( $structure['map'] as $field_id => $target ) {
			if ( null !== $target['child'] ) {
				$this->child_values( $field_id, $target, $group['kids'], $data, $files );
			}
		}

		$first = $group['rows'][0] ?? array();

		return array(
			'source_ref'   => (string) $group['id'],
			'submitted_at' => gmdate( 'c', Cast::int( strtotime( Cast::string( $first['created_at'] ?? null ) . ' UTC' ) ) ),
			'data'         => $data,
			'raw'          => array(
				'item'        => null,
				'orphan_rows' => $group['rows'],
				'children'    => $group['kids'],
			),
			'status'       => 'incomplete',
			'ip'           => $this->valid_ip( $first['ip'] ?? null ),
			'files'        => $files,
		);
	}

	/**
	 * Repeater rows saved without their main entry, which Formidable leaves behind when a
	 * submission fails or is abandoned after its rows were written: one group per submission.
	 *
	 * @return array<int, Group> First row id => group.
	 */
	private function orphans( int $form_id ): array {
		if ( isset( $this->orphans[ $form_id ] ) ) {
			return $this->orphans[ $form_id ];
		}

		$rows   = Cast::rows(
			$this->db->get_results(
				$this->db->prepare( "SELECT i.* FROM {$this->db->prefix}frm_items i WHERE " . $this->orphan_clause( 'i' ) . ' ORDER BY i.id', $form_id ),
				ARRAY_A
			)
		);
		$groups = array();

		if ( $rows ) {
			$metas     = $this->metas( $this->ids_of( $rows ) );
			$repeaters = $this->repeater_fields();

			foreach ( $rows as $row ) {
				$id         = Cast::int( $row['id'] ?? null );
				$child_form = Cast::int( $row['form_id'] ?? null );
				$key        = Cast::string( $row['created_at'] ?? null ) . '|' . Cast::string( $row['ip'] ?? null );
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array(
						'id'   => $id,
						'rows' => array(),
						'kids' => array(),
					);
				}
				$groups[ $key ]['rows'][] = $row;
				$groups[ $key ]['kids'][] = array(
					'id'           => $id,
					'form_id'      => $child_form,
					'parent_field' => $repeaters[ $child_form ] ?? 0,
					'metas'        => $metas[ $id ] ?? array(),
				);
			}
		}

		$by = array();
		foreach ( $groups as $group ) {
			$by[ $group['id'] ] = $group;
		}
		ksort( $by );

		$this->orphans[ $form_id ] = $by;

		return $by;
	}

	/**
	 * Same grouping as orphans(), counted in SQL.
	 */
	private function orphan_count( int $form_id ): int {
		return Cast::int(
			$this->db->get_var(
				$this->db->prepare(
					"SELECT COUNT(DISTINCT CONCAT(i.created_at, '|', IFNULL(i.ip, ''))) FROM {$this->db->prefix}frm_items i WHERE " . $this->orphan_clause( 'i' ),
					$form_id
				)
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<int>
	 */
	private function ids_of( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			$ids[] = Cast::int( $row['id'] ?? null );
		}

		return $ids;
	}

	/**
	 * Rows of the repeater sub-forms of the form given as the single %d placeholder, without a main entry.
	 */
	private function orphan_clause( string $alias ): string {
		return "$alias.parent_item_id = 0 AND $alias.form_id IN (SELECT id FROM {$this->db->prefix}frm_forms WHERE parent_form_id = %d)";
	}

	public function entry_count( int $form_id ): int {
		return Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}frm_items WHERE form_id = %d", $form_id ) ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function fields( int $form_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT * FROM {$this->db->prefix}frm_fields WHERE form_id = %d ORDER BY field_order, id", $form_id ),
			ARRAY_A
		);

		return array_map(
			function ( array $row ): array {
				$row['choices']       = $this->unserialize( $row['options'] ?? null );
				$row['options']       = $this->unserialize( $row['field_options'] ?? null );
				$row['field_options'] = null;

				return $row;
			},
			Cast::rows( $rows )
		);
	}

	/**
	 * @param array<string, mixed>             $field
	 * @param FieldMap                   $map
	 * @param Notes                      $notes
	 * @return list<array<string, mixed>>
	 */
	private function child_fields( int $child_form_id, array $field, array &$map, array &$notes ): array {
		$converted = array();

		foreach ( $this->fields( $child_form_id ) as $child ) {
			$result = $this->convert( $child, $notes );

			if ( null === $result ) {
				continue;
			}

			$converted[]                              = $result;
			$map[ Cast::int( $child['id'] ?? null ) ] = array(
				'name'   => Cast::string( $result['name'] ?? null ),
				'type'   => Cast::string( $child['type'] ?? null ),
				'target' => Cast::string( $result['type'] ?? null ),
				'child'  => Cast::int( $field['id'] ?? null ),
			);
		}

		if ( ! $converted ) {
			$converted[] = array(
				'type'     => 'heading',
				'label'    => $this->field_label( $field ),
				'name'     => 'section_' . Cast::int( $field['id'] ?? null ),
				'settings' => array( 'title' => $this->field_label( $field ) ),
			);
		}

		return $converted;
	}

	/**
	 * @param array<string, mixed>       $field
	 * @param Notes                $notes
	 * @return array<string, mixed>|null
	 */
	private function convert( array $field, array &$notes ): ?array {
		$type   = Cast::string( $field['type'] ?? null );
		$label  = $this->field_label( $field );
		$name   = $this->name( $field );
		$hidden = $this->conditional( $field );
		$base   = array(
			'label'    => $label,
			'name'     => $name,
			'required' => ! empty( $field['required'] ) && ! $hidden,
		);

		if ( $hidden ) {
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'Shown to everyone: its display condition is not taken over, and it is no longer required.', 'awesomeforms' ),
			);
		}

		if ( isset( self::SAME[ $type ] ) ) {
			$converted = array_merge( $base, array( 'type' => self::SAME[ $type ] ) );

			if ( in_array( $type, array( 'radio', 'checkbox', 'select' ), true ) ) {
				$converted['options'] = $this->choices( $field['choices'] ?? null );
			}

			if ( ! in_array( $label, $notes['kept'], true ) ) {
				$notes['kept'][] = $label;
			}

			return $converted;
		}

		switch ( $type ) {
			case 'name':
				$notes['degraded'][] = array(
					'field' => $label,
					'how'   => __( 'First and last name are joined in a single text field.', 'awesomeforms' ),
				);

				return array_merge( $base, array( 'type' => 'text' ) );
			case 'rte':
				return array_merge( $base, array( 'type' => 'textarea' ) );
			case 'time':
			case 'toggle':
				$notes['degraded'][] = array(
					'field' => $label,
					'how'   => __( 'Kept as a text field.', 'awesomeforms' ),
				);

				return array_merge( $base, array( 'type' => 'text' ) );
			case 'html':
			case 'divider':
				$text = $this->text( 'html' === $type ? ( $field['description'] ?? '' ) : $label );

				return '' === $text ? null : array(
					'type'     => 'heading',
					'label'    => mb_substr( $text, 0, 120 ),
					'name'     => $name,
					'settings' => 'divider' === $type ? array( 'title' => mb_substr( $text, 0, 500 ) ) : array( 'content' => mb_substr( $text, 0, 5000 ) ),
				);
			case 'user_id':
				$notes['degraded'][] = array(
					'field' => __( 'WordPress user', 'awesomeforms' ),
					'how'   => __( 'The id of the WordPress account that sent the entry is kept in a hidden field.', 'awesomeforms' ),
				);

				return array(
					'type'  => 'hidden',
					'label' => __( 'WordPress user (imported)', 'awesomeforms' ),
					'name'  => self::USER_FIELD,
				);
			case 'end_divider':
			case 'submit':
			case 'captcha':
				return null;
			default:
				$notes['dropped'][] = array(
					'feature' => $label,
					/* translators: %s: Formidable field type. */
					'detail'  => sprintf( __( 'The Formidable "%s" field has no equivalent; its values stay in the original data of each response.', 'awesomeforms' ), $type ),
				);

				return null;
		}
	}

	/**
	 * @param array{name: string, type: string, target: string, child: int|null} $target
	 * @param mixed                                                               $raw
	 * @return string|array<mixed>
	 */
	private function value( array $target, $raw ) {
		$value = $this->unserialize( $raw );

		switch ( $target['type'] ) {
			case 'name':
				return is_array( $value ) ? trim( implode( ' ', array_filter( $this->strings( $value ), array( $this, 'not_empty' ) ) ) ) : Cast::string( $value );
			case 'address':
				$parts = Cast::map( $value );

				return is_array( $value ) ? array_filter(
					array(
						'street'      => Cast::string( $parts['line1'] ?? null ),
						'street2'     => Cast::string( $parts['line2'] ?? null ),
						'postal_code' => Cast::string( $parts['zip'] ?? null ),
						'city'        => Cast::string( $parts['city'] ?? null ),
						'state'       => Cast::string( $parts['state'] ?? null ),
						'country'     => Cast::string( $parts['country'] ?? null ),
					),
					array( $this, 'not_empty' )
				) : Cast::string( $value );
			case 'checkbox':
				return is_array( $value ) ? $this->strings( $value ) : ( '' === Cast::string( $value ) ? array() : array( Cast::string( $value ) ) );
			default:
				return is_array( $value ) ? implode( ', ', $this->strings( $value ) ) : Cast::string( $value );
		}
	}

	private function not_empty( string $value ): bool {
		return '' !== $value;
	}

	/**
	 * @param array<mixed> $values
	 * @return list<string>
	 */
	private function strings( array $values ): array {
		return array_map(
			function ( $value ): string {
				return Cast::string( $value );
			},
			array_values( $values )
		);
	}

	/**
	 * @param array{name: string, type: string, target: string, child: int|null} $target
	 * @param list<Kid>                                                           $kids
	 * @param array<string, mixed>                                                $data
	 * @param list<array<string, mixed>>                                          $files
	 */
	private function child_values( int $field_id, array $target, array $kids, array &$data, array &$files ): void {
		$instance = 0;

		foreach ( $kids as $kid ) {
			if ( $kid['parent_field'] !== $target['child'] ) {
				continue;
			}
			++$instance;
			$raw = $kid['metas'][ $field_id ] ?? null;
			if ( null === $raw ) {
				continue;
			}
			$name = $target['name'] . '_instance_' . ( $instance - 1 );
			if ( 'file' === $target['target'] ) {
				$files = array_merge( $files, $this->file_refs( $name, $raw ) );
				continue;
			}
			$data[ $name ] = $this->value( $target, $raw );
		}
	}

	/**
	 * @param mixed $raw
	 * @return list<array{field: string, attachment: int, path: ?string, name: string}>
	 */
	private function file_refs( string $field, $raw ): array {
		$ids  = $this->unserialize( $raw );
		$refs = array();

		foreach ( is_array( $ids ) ? $ids : array( $ids ) as $id ) {
			$id = Cast::int( $id );
			if ( $id <= 0 ) {
				continue;
			}
			$path   = get_attached_file( $id );
			$refs[] = array(
				'field'      => $field,
				'attachment' => $id,
				'path'       => is_string( $path ) && '' !== $path ? $path : null,
				'name'       => is_string( $path ) && '' !== $path ? wp_basename( $path ) : 'attachment-' . $id,
			);
		}

		return $refs;
	}

	/**
	 * Counted straight from the source tables, independently of the conversion above.
	 *
	 * @param FieldMap $map
	 * @return array{responses: int, files: int, fields: array<string, int>}
	 */
	private function expected( int $form_id, array $map ): array {
		$fields  = array();
		$files   = 0;
		$items   = "SELECT id FROM {$this->db->prefix}frm_items WHERE form_id = " . $form_id;
		$orphans = "SELECT o.id FROM {$this->db->prefix}frm_items o WHERE " . str_replace( '%d', (string) $form_id, $this->orphan_clause( 'o' ) );

		foreach ( $map as $field_id => $target ) {
			$owner = null === $target['child']
				? "m.item_id IN ($items)"
				: "(m.item_id IN (SELECT id FROM {$this->db->prefix}frm_items WHERE parent_item_id IN ($items)) OR m.item_id IN ($orphans))";

			$values  = $this->db->get_col(
				$this->db->prepare( "SELECT m.meta_value FROM {$this->db->prefix}frm_item_metas m WHERE m.field_id = %d AND $owner", $field_id )
			);
			$parents = null === $target['child'] ? null : $this->db->get_col(
				$this->db->prepare(
					"SELECT DISTINCT IF(i.parent_item_id = 0, CONCAT('o', i.created_at, '|', IFNULL(i.ip, '')), i.parent_item_id) FROM {$this->db->prefix}frm_item_metas m JOIN {$this->db->prefix}frm_items i ON i.id = m.item_id WHERE m.field_id = %d AND $owner AND m.meta_value <> '' AND m.meta_value <> 'a:0:{}'",
					$field_id
				)
			);

			if ( 'file' === $target['target'] ) {
				foreach ( $values as $value ) {
					$ids    = $this->unserialize( $value );
					$files += count(
						array_filter(
							array_map(
								function ( $id ): int {
									return Cast::int( $id );
								},
								is_array( $ids ) ? $ids : array( $ids )
							)
						)
					);
				}
				continue;
			}

			$filled = null === $parents
				? count( array_filter( $values, array( $this, 'filled_meta' ) ) )
				: count( $parents );

			if ( $filled > 0 ) {
				$fields[ $target['name'] ] = $filled;
			}
		}

		if ( $this->has_payments( $form_id ) ) {
			$fields[ self::PAYMENT_FIELD ] = Cast::int( $this->db->get_var( "SELECT COUNT(DISTINCT item_id) FROM {$this->db->prefix}frm_payments WHERE item_id IN ($items)" ) );
		}

		return array(
			'responses' => $this->entry_count( $form_id ) + $this->orphan_count( $form_id ),
			'files'     => $files,
			'fields'    => $fields,
		);
	}

	/**
	 * @param mixed $value Raw meta value.
	 */
	public function filled_meta( $value ): bool {
		$value = $this->unserialize( $value );

		if ( is_array( $value ) ) {
			return count( array_filter( $value, array( $this, 'filled_meta' ) ) ) > 0;
		}

		return '' !== Cast::string( $value );
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, array<int, string>>
	 */
	private function metas( array $ids ): array {
		$rows = $this->db->get_results(
			"SELECT item_id, field_id, meta_value FROM {$this->db->prefix}frm_item_metas WHERE item_id IN (" . implode( ',', $ids ) . ')',
			ARRAY_A
		);
		$by   = array();

		foreach ( Cast::rows( $rows ) as $row ) {
			$by[ Cast::int( $row['item_id'] ?? null ) ][ Cast::int( $row['field_id'] ?? null ) ] = Cast::string( $row['meta_value'] ?? null );
		}

		return $by;
	}

	/**
	 * Repeater entries of each parent entry, in their order, with the repeater field that holds them.
	 *
	 * @param list<int> $ids
	 * @return array<int, list<Kid>>
	 */
	private function children( array $ids ): array {
		$rows = Cast::rows(
			$this->db->get_results(
				"SELECT i.id, i.parent_item_id, i.form_id FROM {$this->db->prefix}frm_items i WHERE i.parent_item_id IN (" . implode( ',', $ids ) . ') ORDER BY i.id',
				ARRAY_A
			)
		);

		if ( ! $rows ) {
			return array();
		}

		$metas     = $this->metas( $this->ids_of( $rows ) );
		$repeaters = $this->repeater_fields();
		$by        = array();

		foreach ( $rows as $row ) {
			$id         = Cast::int( $row['id'] ?? null );
			$child_form = Cast::int( $row['form_id'] ?? null );
			$by[ Cast::int( $row['parent_item_id'] ?? null ) ][] = array(
				'id'           => $id,
				'form_id'      => $child_form,
				'parent_field' => $repeaters[ $child_form ] ?? 0,
				'metas'        => $metas[ $id ] ?? array(),
			);
		}

		return $by;
	}

	/**
	 * @return array<int, int> Child form id => repeater field id.
	 */
	private function repeater_fields(): array {
		/** @var array<int, int>|null $cache */
		static $cache = null;

		if ( null === $cache ) {
			$cache = array();
			foreach ( Cast::rows( $this->db->get_results( "SELECT id, field_options FROM {$this->db->prefix}frm_fields WHERE type = 'divider'", ARRAY_A ) ) as $row ) {
				$options = $this->unserialize( $row['field_options'] ?? null );
				if ( is_array( $options ) && ! empty( $options['form_select'] ) ) {
					$cache[ Cast::int( $options['form_select'] ) ] = Cast::int( $row['id'] ?? null );
				}
			}
		}

		return $cache;
	}

	private function has_payments( int $form_id ): bool {
		$table = $this->db->prefix . 'frm_payments';

		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return false;
		}

		return Cast::int(
			$this->db->get_var(
				$this->db->prepare( "SELECT COUNT(*) FROM $table WHERE item_id IN (SELECT id FROM {$this->db->prefix}frm_items WHERE form_id = %d)", $form_id )
			)
		) > 0;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function payments( array $ids ): array {
		$table = $this->db->prefix . 'frm_payments';

		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}

		$by = array();
		foreach ( Cast::rows( $this->db->get_results( "SELECT * FROM $table WHERE item_id IN (" . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ) ) as $row ) {
			$row['meta_value']                            = $this->unserialize( $row['meta_value'] ?? null ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a column of the payments table, not a query argument.
			$by[ Cast::int( $row['item_id'] ?? null ) ][] = $row;
		}

		return $by;
	}

	/**
	 * @param list<array<string, mixed>> $payments
	 */
	private function payment_text( array $payments ): string {
		return implode(
			' | ',
			array_map(
				function ( array $payment ): string {
					return trim( sprintf( '%s EUR, %s, %s%s', Cast::string( $payment['amount'] ?? null ), Cast::string( $payment['status'] ?? null ), Cast::string( $payment['created_at'] ?? null ), ! empty( $payment['receipt_id'] ) ? ', ' . Cast::string( $payment['receipt_id'] ) : '' ) );
				},
				$payments
			)
		);
	}

	/**
	 * @param mixed $choices
	 * @return list<string>
	 */
	private function choices( $choices ): array {
		$options = array();

		foreach ( is_array( $choices ) ? $choices : array() as $choice ) {
			$value = is_array( $choice ) ? ( $choice['label'] ?? $choice['value'] ?? '' ) : $choice;
			$value = $this->text( $value );
			if ( '' !== $value && ! in_array( $value, $options, true ) ) {
				$options[] = mb_substr( $value, 0, 500 );
			}
		}

		return $options;
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function conditional( array $field ): bool {
		$options    = Cast::map( $field['options'] ?? null );
		$conditions = $options['hide_field'] ?? array();

		return count(
			array_filter(
				is_array( $conditions ) ? $conditions : array( $conditions ),
				function ( $condition ): bool {
					return is_scalar( $condition ) && '' !== (string) $condition;
				}
			)
		) > 0;
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function field_label( array $field ): string {
		$label = $this->text( $field['name'] ?? '' );

		return '' === $label ? Cast::string( $field['field_key'] ?? null ) : mb_substr( $label, 0, 500 );
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function name( array $field ): string {
		$name = (string) preg_replace( '/[^\p{L}\p{M}\p{N}_-]/u', '_', Cast::string( $field['field_key'] ?? null ) );

		return mb_substr( '' === $name ? 'champ_' . Cast::int( $field['id'] ?? null ) : $name, 0, 64 );
	}

	/**
	 * @param list<Page> $pages
	 * @return list<Page>
	 */
	private function ensure_fields( array $pages ): array {
		foreach ( $pages as $index => $page ) {
			if ( ! $page['fields'] ) {
				$title                       = $page['title'] ?? __( 'Page', 'awesomeforms' );
				$pages[ $index ]['fields'][] = array(
					'type'     => 'heading',
					'label'    => $title,
					'name'     => 'page_' . $index,
					'settings' => array( 'title' => $title ),
				);
			}
		}

		return $pages;
	}

	/**
	 * @param mixed $value Raw text.
	 */
	private function text( $value ): string {
		$value = html_entity_decode( wp_strip_all_tags( stripslashes( Cast::string( $value ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	private function unserialize( $value ) {
		return is_string( $value ) ? maybe_unserialize( $value ) : $value;
	}
}
