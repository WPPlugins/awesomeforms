<?php
/**
 * Reads WPForms forms and entries without ever writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

/**
 * @phpstan-type Target array{name: string, type: string, target: string, format: ?string}
 * @phpstan-type Page array{title?: ?string, fields: list<array<string, mixed>>}
 * @phpstan-type Notes array<string, list<mixed>>
 * @phpstan-type Structure array{source_ref: string, title: string, description: ?string, pages: list<array<string, mixed>>, expected: array<string, mixed>, notes: array<string, mixed>, map: array<int, Target>, redacted: list<int>}
 */
class WPForms_Source implements Source {

	const SOURCE = 'wpforms';

	const POST_TYPE = 'wpforms';

	const PAYMENT_FIELD = 'payment';

	const RAW_BUDGET = 245760;

	/**
	 * WPForms type => AwesomeFor.ms type, for fields taken over as is.
	 *
	 * @var array<string, string>
	 */
	const SAME = array(
		'text'          => 'text',
		'textarea'      => 'textarea',
		'richtext'      => 'textarea',
		'email'         => 'email',
		'phone'         => 'phone',
		'url'           => 'url',
		'number'        => 'number',
		'number-slider' => 'number',
		'hidden'        => 'hidden',
		'file-upload'   => 'file',
		'signature'     => 'file',
		'camera'        => 'file',
	);

	/**
	 * Types that hold no value to carry over.
	 *
	 * @var list<string>
	 */
	const LAYOUT = array( 'layout', 'entry-preview', 'internal-information', 'captcha' );

	/**
	 * Card fields never store what the visitor typed.
	 *
	 * @var list<string>
	 */
	const CARDS = array( 'credit-card', 'stripe-credit-card', 'square', 'authorize_net', 'paypal-commerce' );

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var array<int, Structure>
	 */
	private $structures = array();

	/**
	 * @var array<string, bool>
	 */
	private $tables = array();

	public function __construct( ?\wpdb $db = null ) {
		global $wpdb;
		/** @var \wpdb $wpdb */
		$this->db = $db ?? $wpdb;
	}

	public function id(): string {
		return self::SOURCE;
	}

	public function label(): string {
		return 'WPForms';
	}

	public function needle(): string {
		return 'wpforms';
	}

	public function site_ref(): string {
		return Cast::string( wp_parse_url( home_url(), PHP_URL_HOST ) ) . ':' . self::SOURCE . ':';
	}

	public function replace_in_content( string $content, int $form_id, string $replacement ): string {
		return self::replace_markup( $content, $form_id, $replacement );
	}

	public function replace_in_layout( string $layout, int $form_id, string $replacement ): string {
		if ( false === strpos( $layout, 'wpforms' ) ) {
			return $layout;
		}

		return Switchover::replace_widgets(
			$layout,
			function ( array $element ) use ( $form_id ): bool {
				$settings = Cast::map( $element['settings'] ?? null );
				$shown    = Cast::string( $settings['form_id'] ?? '' );

				return 'wpforms' === ( $element['widgetType'] ?? '' ) && (string) $form_id === $shown;
			},
			$replacement,
			array( 'form_id', 'display_form_name', 'display_form_description' )
		);
	}

	/**
	 * WPForms shortcodes and form selector blocks of this form become $replacement.
	 */
	public static function replace_markup( string $content, int $form_id, string $replacement ): string {
		$id = preg_quote( (string) $form_id, '/' );

		$content = (string) preg_replace( '/\[wpforms\b[^\]]*?\bid=(["\']?)' . $id . '\1(?=[\s\]\/])[^\]]*\]/i', $replacement, $content );

		return (string) preg_replace( '/<!--\s+wp:wpforms\/form-selector\s+(\{[^}]*"formId"\s*:\s*"?' . $id . '"?(?=[,}\s])[^}]*\})\s+\/-->/', '<!-- wp:shortcode -->' . $replacement . '<!-- /wp:shortcode -->', $content );
	}

	public function available(): bool {
		return $this->has_table( 'wpforms_entries' ) || Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->posts} WHERE post_type = %s AND post_status <> 'auto-draft'", self::POST_TYPE ) ) ) > 0;
	}

	/**
	 * Every form post, plus the forms deleted since their entries were taken, which still hold entries.
	 *
	 * @return list<array{id: int, name: string, entries: int}>
	 */
	public function forms(): array {
		$counts = $this->entry_counts();
		$forms  = array();

		$posts = Cast::rows(
			$this->db->get_results(
				$this->db->prepare( "SELECT ID, post_title, post_status FROM {$this->db->posts} WHERE post_type = %s AND post_status <> 'auto-draft' ORDER BY ID", self::POST_TYPE ),
				ARRAY_A
			)
		);

		foreach ( $posts as $post ) {
			$id      = Cast::int( $post['ID'] );
			$name    = Cast::filled( $this->text( $post['post_title'] ), __( 'Untitled form', 'awesomeforms' ) );
			$forms[] = array(
				'id'      => $id,
				'name'    => 'trash' === $post['post_status'] ? $name . ' (' . __( 'trash', 'awesomeforms' ) . ')' : $name,
				'entries' => $counts[ $id ] ?? 0,
			);
			unset( $counts[ $id ] );
		}

		foreach ( $counts as $id => $count ) {
			$forms[] = array(
				'id'      => (int) $id,
				/* translators: %d: form id. */
				'name'    => sprintf( __( 'Deleted form %d', 'awesomeforms' ), $id ),
				'entries' => $count,
			);
		}

		return $forms;
	}

	/**
	 * @return Structure
	 */
	public function structure( int $form_id ): array {
		if ( isset( $this->structures[ $form_id ] ) ) {
			return $this->structures[ $form_id ];
		}

		$post     = $this->post( $form_id );
		$data     = null !== $post ? $this->decode( $post['post_content'] ) : array();
		$settings = Cast::map( $data['settings'] ?? null );
		$notes    = array(
			'kept'     => array(),
			'degraded' => array(),
			'dropped'  => array(),
		);
		$built    = $this->pages( $form_id, Cast::array( $data['fields'] ?? null ), $notes );

		$this->describe_form( $form_id, $settings, $notes, $post );

		if ( $this->has_payments( $form_id ) ) {
			$built['pages'][ count( $built['pages'] ) - 1 - (int) $built['legacy'] ]['fields'][] = array(
				'type'  => 'hidden',
				'label' => __( 'Online payment (imported)', 'awesomeforms' ),
				'name'  => self::PAYMENT_FIELD,
			);
			$notes['degraded'][] = array(
				'field' => __( 'Online payment', 'awesomeforms' ),
				'how'   => __( 'The amount, status and date of each payment are kept in a hidden field; the form no longer takes payments.', 'awesomeforms' ),
			);
		}

		$title = $this->text( $settings['form_title'] ?? '' );
		if ( '' === $title && null !== $post ) {
			$title = $this->text( $post['post_title'] ?? '' );
		}

		$structure = array(
			'source_ref'  => $this->site_ref() . $form_id,
			'title'       => Cast::filled( $title, sprintf( /* translators: %d: form id. */ __( 'Deleted form %d', 'awesomeforms' ), $form_id ) ),
			'description' => $this->nullable_text( $settings['form_desc'] ?? '' ),
			'pages'       => $this->ensure_fields( $built['pages'] ),
			'expected'    => $this->expected( $form_id, $built['map'] ),
			'notes'       => $notes,
			'map'         => $built['map'],
			'redacted'    => $built['redacted'],
		);

		$this->structures[ $form_id ] = $structure;

		return $structure;
	}

	/**
	 * Entries after a given id, as import payloads keyed by AwesomeFor.ms field names.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries( int $form_id, int $after_id, int $limit ): array {
		if ( ! $this->has_table( 'wpforms_entries' ) ) {
			return array();
		}

		$structure = $this->structure( $form_id );
		$rows      = Cast::rows(
			$this->db->get_results(
				$this->db->prepare(
					"SELECT * FROM {$this->db->prefix}wpforms_entries WHERE form_id = %d AND entry_id > %d ORDER BY entry_id LIMIT %d",
					$form_id,
					$after_id,
					$limit
				),
				ARRAY_A
			)
		);

		if ( ! $rows ) {
			return array();
		}

		$ids      = array_map(
			function ( array $row ): int {
				return Cast::int( $row['entry_id'] ?? 0 );
			},
			$rows
		);
		$values   = $this->field_rows( $ids );
		$metas    = $this->rows_by_entry( 'wpforms_entry_meta', $ids );
		$payments = $this->rows_by_entry( 'wpforms_payments', $ids );
		$entries  = array();

		foreach ( $rows as $row ) {
			$entry_id  = Cast::int( $row['entry_id'] );
			$entries[] = $this->entry( $structure, $row, $values[ $entry_id ] ?? array(), $metas[ $entry_id ] ?? array(), $payments[ $entry_id ] ?? array() );
		}

		return $entries;
	}

	/**
	 * @param Structure                                                  $structure
	 * @param array<string, mixed>                                       $row
	 * @param array<int, list<array<string, mixed>>>                     $stored
	 * @param list<array<string, mixed>>                                 $metas
	 * @param list<array<string, mixed>>                                 $payments
	 * @return array<string, mixed>
	 */
	private function entry( array $structure, array $row, array $stored, array $metas, array $payments ): array {
		$data     = array();
		$files    = array();
		$json     = $this->entry_json( $row );
		$raw_rows = array();

		foreach ( $stored as $field_id => $list ) {
			if ( in_array( $field_id, $structure['redacted'], true ) ) {
				continue;
			}
			foreach ( $list as $item ) {
				$raw_rows[] = $item;
			}
			if ( ! isset( $structure['map'][ $field_id ] ) ) {
				continue;
			}

			$target = $structure['map'][ $field_id ];
			$text   = implode(
				"\n",
				array_map(
					function ( array $item ): string {
						return Cast::string( $item['value'] ?? '' );
					},
					$list
				)
			);

			if ( '' === $text ) {
				continue;
			}

			if ( 'file' === $target['target'] ) {
				$files = array_merge( $files, $this->file_refs( $target['name'], $text, Cast::map( $json[ $field_id ] ?? null ) ) );
				continue;
			}

			$data[ $target['name'] ] = $this->value( $target, $text );
		}

		if ( $payments ) {
			$data[ self::PAYMENT_FIELD ] = $this->payment_text( $payments );
		}

		unset( $row['fields'] );
		$raw = array(
			'entry'    => $row,
			'fields'   => $raw_rows,
			'meta'     => $metas,
			'payments' => $payments,
		);

		$raw['fields_json'] = $this->json_without_secrets( $json, $structure['redacted'] );
		if ( strlen( Cast::string( wp_json_encode( array( $data, $raw ) ) ) ) > self::RAW_BUDGET ) {
			unset( $raw['fields_json'] );
			$raw['fields_json_omitted'] = true;
		}

		$status = strtolower( trim( Cast::string( $row['status'] ?? '' ) ) );
		$ip     = Cast::string( $row['ip_address'] ?? '' );

		return array(
			'source_ref'   => (string) Cast::int( $row['entry_id'] ),
			'submitted_at' => $this->iso( Cast::string( $row['date'] ?? '' ) ),
			'data'         => $data,
			'raw'          => $raw,
			'status'       => '' === $status ? 'complete' : mb_substr( $status, 0, 64 ),
			'ip'           => filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null,
			'files'        => $files,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<int, mixed>
	 */
	private function entry_json( array $row ): array {
		$decoded = json_decode( Cast::string( $row['fields'] ?? '' ), true );
		$json    = array();

		foreach ( Cast::array( $decoded ) as $key => $item ) {
			$json[ (int) $key ] = $item;
		}

		return $json;
	}

	/**
	 * @param array<int, mixed> $json
	 * @param list<int>         $redacted
	 * @return array<int, mixed>
	 */
	private function json_without_secrets( array $json, array $redacted ): array {
		foreach ( $redacted as $id ) {
			unset( $json[ $id ] );
		}

		return $json;
	}

	private function iso( string $date ): string {
		$time = strtotime( $date . ' UTC' );

		return gmdate( 'c', false === $time ? 0 : $time );
	}

	/**
	 * Builds the pages from the form definition, then adds a page for stored values the form no longer defines.
	 *
	 * @param array<mixed> $definitions
	 * @param Notes        $notes
	 * @return array{pages: list<Page>, map: array<int, Target>, redacted: list<int>, legacy: bool}
	 */
	private function pages( int $form_id, array $definitions, array &$notes ): array {
		$pages    = array();
		$page     = array(
			'title'  => null,
			'fields' => array(),
		);
		$map      = array();
		$redacted = array();

		foreach ( $definitions as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$field       = Cast::map( $field );
			$field['id'] = Cast::int( $field['id'] ?? $key );
			$type        = Cast::string( $field['type'] ?? '' );

			if ( 'pagebreak' === $type ) {
				if ( ! in_array( $field['position'] ?? '', array( 'top', 'bottom' ), true ) ) {
					if ( $page['fields'] ) {
						$pages[] = $page;
					}
					$page = array(
						'title'  => null,
						'fields' => array(),
					);
				}
				continue;
			}

			if ( 'password' === $type ) {
				$redacted[]         = Cast::int( $field['id'] );
				$notes['dropped'][] = array(
					'feature' => $this->field_label( $field ),
					'detail'  => __( 'Password values are left out on purpose and are not sent.', 'awesomeforms' ),
				);
				continue;
			}

			$this->add( $field, $page, $map, $notes );
		}

		if ( $page['fields'] || ! $pages ) {
			$pages[] = $page;
		}

		$legacy = array(
			'title'  => __( 'Fields removed from the form', 'awesomeforms' ),
			'fields' => array(),
		);

		foreach ( $this->legacy_fields( $form_id, $map, $redacted ) as $field ) {
			$this->add( $field, $legacy, $map, $notes, true );
		}

		if ( $legacy['fields'] ) {
			$pages[]             = $legacy;
			$notes['degraded'][] = array(
				'field' => __( 'Fields removed from the form', 'awesomeforms' ),
				'how'   => __( 'Entries still hold values for fields that are no longer in the form: they are kept in a separate page, as text.', 'awesomeforms' ),
			);
		}

		return array(
			'pages'    => $pages,
			'map'      => $map,
			'redacted' => $redacted,
			'legacy'   => (bool) $legacy['fields'],
		);
	}

	/**
	 * @param array<string, mixed> $field
	 * @param Page                 $page
	 * @param array<int, Target>   $map
	 * @param Notes                $notes
	 */
	private function add( array $field, array &$page, array &$map, array &$notes, bool $legacy = false ): void {
		$converted = $this->convert( $field, $notes, $legacy );

		if ( null === $converted ) {
			return;
		}

		$page['fields'][]                 = $converted['field'];
		$map[ Cast::int( $field['id'] ) ] = array(
			'name'   => Cast::string( $converted['field']['name'] ?? '' ),
			'type'   => Cast::string( $field['type'] ?? '' ),
			'target' => Cast::string( $converted['field']['type'] ?? '' ),
			'format' => $converted['format'],
		);
	}

	/**
	 * Field ids that have values in the entries of the form but no mapped field, with what the entries know of them.
	 *
	 * @param array<int, Target> $map
	 * @param list<int>          $redacted
	 * @return list<array<string, mixed>>
	 */
	private function legacy_fields( int $form_id, array $map, array $redacted ): array {
		if ( ! $this->has_table( 'wpforms_entry_fields' ) ) {
			return array();
		}

		$found = array();
		foreach ( Cast::list(
			$this->db->get_col(
				$this->db->prepare(
					"SELECT DISTINCT f.field_id FROM {$this->db->prefix}wpforms_entry_fields f
				JOIN {$this->db->prefix}wpforms_entries e ON e.entry_id = f.entry_id
				WHERE e.form_id = %d ORDER BY f.field_id",
					$form_id
				)
			)
		) as $id ) {
			$id = Cast::int( $id );
			if ( isset( $map[ $id ] ) || in_array( $id, $redacted, true ) ) {
				continue;
			}
			$known   = $this->known_field( $form_id, $id );
			$found[] = array(
				'id'    => $id,
				'type'  => $known['type'],
				'label' => $known['label'],
			);
		}

		return $found;
	}

	/**
	 * What the latest entry that has this field says about it (its label and type).
	 *
	 * @return array{type: string, label: string}
	 */
	private function known_field( int $form_id, int $id ): array {
		$json = $this->db->get_var(
			$this->db->prepare(
				"SELECT fields FROM {$this->db->prefix}wpforms_entries WHERE form_id = %d AND fields LIKE %s ORDER BY entry_id DESC LIMIT 1",
				$form_id,
				'%' . $this->db->esc_like( '"' . $id . '":{' ) . '%'
			)
		);
		$data = Cast::array( json_decode( Cast::string( $json ), true ) );
		$info = Cast::map( $data[ $id ] ?? null );

		return array(
			'type'  => Cast::string( $info['type'] ?? 'text' ),
			/* translators: %d: field id. */
			'label' => Cast::filled( $this->text( $info['name'] ?? '' ), sprintf( __( 'Field %d', 'awesomeforms' ), $id ) ),
		);
	}

	/**
	 * @param array<string, mixed> $field
	 * @param Notes                $notes
	 * @return array{field: array<string, mixed>, format: ?string}|null
	 */
	private function convert( array $field, array &$notes, bool $legacy = false ): ?array {
		$type    = Cast::string( $field['type'] ?? '' );
		$label   = $this->field_label( $field );
		$hidden  = ! empty( $field['conditional_logic'] ) && ! empty( $field['conditionals'] );
		$base    = array(
			'label'    => $label,
			'name'     => $this->name( $field ),
			'required' => ! empty( $field['required'] ) && ! $hidden,
		);
		$format  = null;
		$handled = true;

		if ( in_array( $type, self::LAYOUT, true ) ) {
			return null;
		}

		if ( in_array( $type, self::CARDS, true ) ) {
			$notes['dropped'][] = array(
				'feature' => $label,
				'detail'  => __( 'Card details are never stored by WPForms: there is nothing to import.', 'awesomeforms' ),
			);

			return null;
		}

		if ( 'repeater' === $type ) {
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'The repeated rows are not rebuilt; their values are kept as text.', 'awesomeforms' ),
			);

			return null;
		}

		if ( 'html' === $type || 'content' === $type || 'divider' === $type ) {
			return $this->heading( $field, $type, $base );
		}

		if ( $hidden ) {
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'Shown to everyone: its display condition is not taken over, and it is no longer required.', 'awesomeforms' ),
			);
		}

		$converted = $this->typed( $field, $type, $base, $format, $notes, $handled );

		if ( $handled && ! in_array( $label, $notes['kept'], true ) && ! $legacy ) {
			$notes['kept'][] = $label;
		}

		return array(
			'field'  => $converted,
			'format' => $format,
		);
	}

	/**
	 * @param array<string, mixed> $field
	 * @param array<string, mixed> $base
	 * @param Notes                $notes
	 * @return array<string, mixed>
	 */
	private function typed( array $field, string $type, array $base, ?string &$format, array &$notes, bool &$handled ): array {
		if ( isset( self::SAME[ $type ] ) ) {
			return array_merge( $base, array( 'type' => self::SAME[ $type ] ) );
		}

		switch ( $type ) {
			case 'rating':
				$scale = Cast::int( $field['scale'] ?? 5 );

				return array_merge(
					$base,
					array(
						'type'     => 'rating',
						'settings' => array( 'scale' => max( 3, min( 10, $scale ) ) ),
					)
				);
			case 'radio':
			case 'select':
			case 'checkbox':
			case 'gdpr-checkbox':
				return $this->choice_field( $field, $type, $base, $notes, $handled );
			case 'name':
				if ( 'simple' !== ( $field['format'] ?? 'simple' ) ) {
					$handled             = false;
					$notes['degraded'][] = array(
						'field' => Cast::string( $base['label'] ),
						'how'   => __( 'First and last name are joined in a single text field.', 'awesomeforms' ),
					);
				}

				return array_merge( $base, array( 'type' => 'text' ) );
			case 'date-time':
				return $this->date_field( $field, $base, $format, $notes, $handled );
			case 'address':
				$handled             = false;
				$notes['degraded'][] = array(
					'field' => Cast::string( $base['label'] ),
					'how'   => __( 'WPForms stores the address as a single text: it is kept as a text area.', 'awesomeforms' ),
				);

				return array_merge( $base, array( 'type' => 'textarea' ) );
			default:
				$handled             = false;
				$notes['degraded'][] = array(
					'field' => Cast::string( $base['label'] ),
					/* translators: %s: WPForms field type. */
					'how'   => sprintf( __( 'The WPForms "%s" field has no equivalent: its values are kept as text.', 'awesomeforms' ), $type ),
				);

				return array_merge( $base, array( 'type' => 'textarea' ) );
		}
	}

	/**
	 * @param array<string, mixed> $field
	 * @param array<string, mixed> $base
	 * @param Notes                $notes
	 * @return array<string, mixed>
	 */
	private function choice_field( array $field, string $type, array $base, array &$notes, bool &$handled ): array {
		$options = $this->choices( $field );

		if ( ! $options ) {
			$handled             = false;
			$notes['degraded'][] = array(
				'field' => Cast::string( $base['label'] ),
				'how'   => __( 'Its choices are built when the form is shown: the answers are kept as text.', 'awesomeforms' ),
			);

			return array_merge( $base, array( 'type' => 'text' ) );
		}

		$multiple = 'select' === $type && ! empty( $field['multiple'] );
		if ( $multiple ) {
			$handled             = false;
			$notes['degraded'][] = array(
				'field' => Cast::string( $base['label'] ),
				'how'   => __( 'The multiple-choice dropdown becomes checkboxes.', 'awesomeforms' ),
			);
		}

		return array_merge(
			$base,
			array(
				'type'    => $multiple || 'gdpr-checkbox' === $type ? 'checkbox' : $type,
				'options' => $options,
			)
		);
	}

	/**
	 * @param array<string, mixed> $field
	 * @param array<string, mixed> $base
	 * @param Notes                $notes
	 * @return array<string, mixed>
	 */
	private function date_field( array $field, array $base, ?string &$format, array &$notes, bool &$handled ): array {
		if ( 'date' === ( $field['format'] ?? 'date-time' ) && in_array( $field['date_format'] ?? 'm/d/Y', array( 'm/d/Y', 'd/m/Y', 'F j, Y' ), true ) ) {
			$format = Cast::string( $field['date_format'] ?? 'm/d/Y' );

			return array_merge( $base, array( 'type' => 'date' ) );
		}

		$handled             = false;
		$notes['degraded'][] = array(
			'field' => Cast::string( $base['label'] ),
			'how'   => __( 'Kept as a text field, with the date and time as they were entered.', 'awesomeforms' ),
		);

		return array_merge( $base, array( 'type' => 'text' ) );
	}

	/**
	 * @param array<string, mixed> $field
	 * @param array<string, mixed> $base
	 * @return array{field: array<string, mixed>, format: ?string}|null
	 */
	private function heading( array $field, string $type, array $base ): ?array {
		$text = $this->text( 'divider' === $type ? ( $field['label'] ?? '' ) : ( $field['code'] ?? $field['content'] ?? '' ) );

		if ( '' === $text ) {
			return null;
		}

		return array(
			'field'  => array(
				'type'     => 'heading',
				'label'    => mb_substr( $text, 0, 120 ),
				'name'     => Cast::string( $base['name'] ),
				'settings' => 'divider' === $type ? array( 'title' => mb_substr( $text, 0, 500 ) ) : array( 'content' => mb_substr( $text, 0, 5000 ) ),
			),
			'format' => null,
		);
	}

	/**
	 * @param Target $target
	 * @return string|list<string>
	 */
	private function value( array $target, string $text ) {
		if ( 'checkbox' === $target['target'] ) {
			$list = self::non_empty( array_map( 'trim', explode( "\n", $text ) ) );

			return $list ? $list : $text;
		}

		if ( 'date' === $target['target'] && null !== $target['format'] ) {
			return self::iso_date( $text, $target['format'] );
		}

		return $text;
	}

	/**
	 * The day as Y-m-d when the text matches the field's date format, the text itself otherwise.
	 */
	public static function iso_date( string $text, string $format ): string {
		$date = \DateTime::createFromFormat( '!' . $format, trim( $text ), new \DateTimeZone( 'UTC' ) );
		$last = \DateTime::getLastErrors();

		if ( false === $date || ( false !== $last && ( $last['warning_count'] > 0 || $last['error_count'] > 0 ) ) ) {
			return $text;
		}

		return $date->format( 'Y-m-d' );
	}

	/**
	 * The addresses listed in a file field's value, one per line.
	 *
	 * @return list<string>
	 */
	public static function urls( string $text ): array {
		$parts = preg_split( '/\s+/', $text );

		return self::non_empty( array_map( 'trim', false === $parts ? array() : $parts ) );
	}

	/**
	 * @param array<string> $values
	 * @return list<string>
	 */
	private static function non_empty( array $values ): array {
		return array_values(
			array_filter(
				$values,
				function ( string $value ): bool {
					return '' !== $value;
				}
			)
		);
	}

	/**
	 * @param array<string, mixed> $info What the entry's JSON says about the field.
	 * @return list<array{field: string, attachment: int, path: ?string, name: string, source_ref: string}>
	 */
	private function file_refs( string $field, string $text, array $info ): array {
		$known = array();
		foreach ( Cast::array( $info['value_raw'] ?? null ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['value'] ) ) {
				$known[ Cast::string( $item['value'] ) ] = Cast::map( $item );
			}
		}

		$refs = array();
		foreach ( self::urls( $text ) as $url ) {
			$item   = $known[ $url ] ?? array();
			$path   = $this->path_of( $url );
			$refs[] = array(
				'field'      => $field,
				'attachment' => Cast::int( $item['attachment_id'] ?? 0 ),
				'path'       => $path,
				'name'       => Cast::filled( Cast::string( $item['file_original'] ?? '' ), wp_basename( Cast::string( wp_parse_url( $url, PHP_URL_PATH ) ) ) ),
				'source_ref' => 'file:' . md5( $url ),
			);
		}

		return $refs;
	}

	/**
	 * Where a file of the uploads folder lives on disk; null when the address is not one of this site's uploads.
	 */
	private function path_of( string $url ): ?string {
		$uploads = wp_get_upload_dir();
		$base    = (string) preg_replace( '#^https?:#i', '', $uploads['baseurl'] );
		$plain   = (string) preg_replace( '#^https?:#i', '', $url );

		if ( 0 === strpos( $plain, $base . '/' ) ) {
			$relative = rawurldecode( (string) strtok( substr( $plain, strlen( $base ) + 1 ), '?#' ) );

			if ( '' !== $relative && false === strpos( $relative, '..' ) ) {
				return rtrim( $uploads['basedir'], '/' ) . '/' . $relative;
			}
		}

		$id   = function_exists( 'attachment_url_to_postid' ) ? attachment_url_to_postid( $url ) : 0;
		$path = $id ? get_attached_file( $id ) : false;

		return is_string( $path ) && '' !== $path ? $path : null;
	}

	/**
	 * Counted straight from the source tables, independently of the conversion above.
	 *
	 * @param array<int, Target> $map
	 * @return array{responses: int, files: int, fields: array<string, int>}
	 */
	private function expected( int $form_id, array $map ): array {
		$fields = array();
		$files  = 0;

		if ( $this->has_table( 'wpforms_entries' ) && $this->has_table( 'wpforms_entry_fields' ) ) {
			$from = "FROM {$this->db->prefix}wpforms_entry_fields f JOIN {$this->db->prefix}wpforms_entries e ON e.entry_id = f.entry_id WHERE e.form_id = %d AND f.field_id = %d";

			foreach ( $map as $field_id => $target ) {
				if ( 'file' === $target['target'] ) {
					foreach ( Cast::list( $this->db->get_col( $this->db->prepare( "SELECT f.value $from", $form_id, $field_id ) ) ) as $value ) {
						$files += count( self::urls( Cast::string( $value ) ) );
					}
					continue;
				}

				$filled = Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(DISTINCT f.entry_id) $from AND f.value <> ''", $form_id, $field_id ) ) );

				if ( $filled > 0 ) {
					$fields[ $target['name'] ] = $filled;
				}
			}
		}

		if ( $this->has_payments( $form_id ) ) {
			$fields[ self::PAYMENT_FIELD ] = Cast::int(
				$this->db->get_var(
					$this->db->prepare( "SELECT COUNT(DISTINCT p.entry_id) FROM {$this->db->prefix}wpforms_payments p JOIN {$this->db->prefix}wpforms_entries e ON e.entry_id = p.entry_id WHERE e.form_id = %d", $form_id )
				)
			);
		}

		return array(
			'responses' => $this->entry_count( $form_id ),
			'files'     => $files,
			'fields'    => $fields,
		);
	}

	public function entry_count( int $form_id ): int {
		if ( ! $this->has_table( 'wpforms_entries' ) ) {
			return 0;
		}

		return Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}wpforms_entries WHERE form_id = %d", $form_id ) ) );
	}

	/**
	 * @return array<int, int> Form id => number of entries, whatever their status.
	 */
	private function entry_counts(): array {
		if ( ! $this->has_table( 'wpforms_entries' ) ) {
			return array();
		}

		$counts = array();
		foreach ( Cast::rows( $this->db->get_results( "SELECT form_id, COUNT(*) AS entries FROM {$this->db->prefix}wpforms_entries GROUP BY form_id ORDER BY form_id", ARRAY_A ) ) as $row ) {
			$counts[ Cast::int( $row['form_id'] ) ] = Cast::int( $row['entries'] );
		}

		return $counts;
	}

	/**
	 * Notes about the form's settings and entries that the import cannot carry over, so none goes unmentioned.
	 *
	 * @param array<string, mixed>      $settings
	 * @param Notes                     $notes
	 * @param array<string, mixed>|null $post
	 */
	private function describe_form( int $form_id, array $settings, array &$notes, ?array $post ): void {
		if ( null === $post ) {
			$notes['degraded'][] = array(
				'field' => __( 'Deleted form', 'awesomeforms' ),
				'how'   => __( 'The form no longer exists in WPForms: it is rebuilt from its entries, with generic fields.', 'awesomeforms' ),
			);
		}

		if ( ! $this->has_table( 'wpforms_entries' ) ) {
			$stored             = null !== $post ? Cast::int( get_post_meta( $form_id, 'wpforms_entries_count', true ) ) : 0;
			$notes['dropped'][] = array(
				'feature' => __( 'Entries', 'awesomeforms' ),
				'detail'  => $stored > 0
					/* translators: %d: number of entries. */
					? sprintf( __( 'WPForms Lite does not keep entries on the site: only the form is imported (WPForms counted %d submissions).', 'awesomeforms' ), $stored )
					: __( 'WPForms Lite does not keep entries on the site: only the form is imported.', 'awesomeforms' ),
			);
		}

		if ( ! empty( $settings['disable_entries'] ) && $this->entry_count( $form_id ) > 0 ) {
			$notes['degraded'][] = array(
				'field' => __( 'Entries', 'awesomeforms' ),
				'how'   => __( 'This form stopped storing entries at some point: only those stored before are imported.', 'awesomeforms' ),
			);
		}

		foreach ( $this->statuses( $form_id ) as $status => $count ) {
			$notes['degraded'][] = array(
				'field' => __( 'Entry status', 'awesomeforms' ),
				/* translators: 1: number of entries, 2: WPForms entry status. */
				'how'   => sprintf( __( 'Entries with the WPForms status "%2$s": %1$d. They are imported, with that status kept.', 'awesomeforms' ), $count, $status ),
			);
		}

		$features = array(
			'notification_enable' => __( 'Email notifications', 'awesomeforms' ),
			'save_resume_enable'  => __( 'Save and resume', 'awesomeforms' ),
			'survey_enable'       => __( 'Survey reports', 'awesomeforms' ),
		);

		foreach ( $features as $key => $feature ) {
			if ( ! empty( $settings[ $key ] ) ) {
				$notes['dropped'][] = array(
					'feature' => $feature,
					'detail'  => __( 'Set it up again in AwesomeFor.ms.', 'awesomeforms' ),
				);
			}
		}

		if ( ! empty( $settings['confirmations'] ) ) {
			$notes['dropped'][] = array(
				'feature' => __( 'Confirmation messages', 'awesomeforms' ),
				'detail'  => __( 'Set it up again in AwesomeFor.ms.', 'awesomeforms' ),
			);
		}
	}

	/**
	 * @return array<string, int> Status => entries, for the entries that have one.
	 */
	private function statuses( int $form_id ): array {
		if ( ! $this->has_table( 'wpforms_entries' ) ) {
			return array();
		}

		$counts = array();
		foreach ( Cast::rows(
			$this->db->get_results(
				$this->db->prepare( "SELECT status, COUNT(*) AS entries FROM {$this->db->prefix}wpforms_entries WHERE form_id = %d AND status <> '' GROUP BY status ORDER BY status", $form_id ),
				ARRAY_A
			)
		) as $row ) {
			$counts[ strtolower( trim( Cast::string( $row['status'] ) ) ) ] = Cast::int( $row['entries'] );
		}

		return $counts;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, array<int, list<array<string, mixed>>>> Entry id => field id => rows.
	 */
	private function field_rows( array $ids ): array {
		if ( ! $this->has_table( 'wpforms_entry_fields' ) ) {
			return array();
		}

		$by = array();
		foreach ( Cast::rows(
			$this->db->get_results(
				"SELECT id, entry_id, field_id, value, date FROM {$this->db->prefix}wpforms_entry_fields WHERE entry_id IN (" . implode( ',', $ids ) . ') ORDER BY id',
				ARRAY_A
			)
		) as $row ) {
			if ( null === $row['value'] ) {
				$row['value'] = '';
			}
			$by[ Cast::int( $row['entry_id'] ) ][ Cast::int( $row['field_id'] ) ][] = $row;
		}

		return $by;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function rows_by_entry( string $table, array $ids ): array {
		if ( ! $this->has_table( $table ) ) {
			return array();
		}

		$by = array();
		foreach ( Cast::rows( $this->db->get_results( "SELECT * FROM {$this->db->prefix}$table WHERE entry_id IN (" . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ) ) as $row ) {
			$by[ Cast::int( $row['entry_id'] ) ][] = $row;
		}

		return $by;
	}

	private function has_payments( int $form_id ): bool {
		if ( ! $this->has_table( 'wpforms_payments' ) || ! $this->has_table( 'wpforms_entries' ) ) {
			return false;
		}

		return Cast::int(
			$this->db->get_var(
				$this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}wpforms_payments p JOIN {$this->db->prefix}wpforms_entries e ON e.entry_id = p.entry_id WHERE e.form_id = %d", $form_id )
			)
		) > 0;
	}

	/**
	 * @param list<array<string, mixed>> $payments
	 */
	private function payment_text( array $payments ): string {
		return implode(
			' | ',
			array_map(
				function ( array $payment ): string {
					return trim( sprintf( '%s %s, %s, %s%s', Cast::string( $payment['total_amount'] ?? '' ), Cast::string( $payment['currency'] ?? '' ), Cast::string( $payment['status'] ?? '' ), Cast::string( $payment['date_created_gmt'] ?? '' ), ! empty( $payment['transaction_id'] ) ? ', ' . Cast::string( $payment['transaction_id'] ) : '' ) );
				},
				$payments
			)
		);
	}

	private function has_table( string $name ): bool {
		if ( ! isset( $this->tables[ $name ] ) ) {
			$table                 = $this->db->prefix . $name;
			$this->tables[ $name ] = $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
		}

		return $this->tables[ $name ];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function post( int $form_id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT ID, post_title, post_content, post_status FROM {$this->db->posts} WHERE ID = %d AND post_type = %s", $form_id, self::POST_TYPE ),
			ARRAY_A
		);

		return is_array( $row ) ? Cast::map( $row ) : null;
	}

	/**
	 * @param mixed $content Stored post content.
	 * @return array<string, mixed>
	 */
	private function decode( $content ): array {
		return Cast::map( json_decode( Cast::string( $content ), true ) );
	}

	/**
	 * @param array<string, mixed> $field
	 * @return list<string>
	 */
	private function choices( array $field ): array {
		$options = array();
		$values  = ! empty( $field['show_values'] );

		foreach ( Cast::array( $field['choices'] ?? null ) as $choice ) {
			$label = $this->text( is_array( $choice ) ? ( $choice['label'] ?? '' ) : $choice );
			$value = $values && is_array( $choice ) ? $this->text( $choice['value'] ?? '' ) : '';
			$value = '' !== $value ? $value : $label;
			if ( '' !== $value && ! in_array( $value, $options, true ) ) {
				$options[] = mb_substr( $value, 0, 500 );
			}
		}

		return $options;
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function field_label( array $field ): string {
		$label = $this->text( $field['label'] ?? '' );

		return '' === $label ? 'field_' . Cast::int( $field['id'] ) : mb_substr( $label, 0, 500 );
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function name( array $field ): string {
		$slug = trim( (string) preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', '_', mb_strtolower( $this->field_label( $field ) ) ), '_' );

		return mb_substr( $slug, 0, 56 ) . ( '' === $slug ? '' : '_' ) . Cast::int( $field['id'] );
	}

	/**
	 * @param list<Page> $pages
	 * @return list<Page>
	 */
	private function ensure_fields( array $pages ): array {
		foreach ( $pages as $index => $page ) {
			if ( ! $page['fields'] ) {
				$pages[ $index ]['fields'][] = array(
					'type'     => 'heading',
					'label'    => $page['title'] ?? __( 'Page', 'awesomeforms' ),
					'name'     => 'page_' . $index,
					'settings' => array( 'title' => $page['title'] ?? __( 'Page', 'awesomeforms' ) ),
				);
			}
		}

		return $pages;
	}

	/**
	 * @param mixed $value Any value.
	 */
	private function text( $value ): string {
		$value = html_entity_decode( wp_strip_all_tags( stripslashes( Cast::string( $value ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * @param mixed $value Any value.
	 */
	private function nullable_text( $value ): ?string {
		$text = $this->text( $value );

		return '' === $text ? null : $text;
	}
}
