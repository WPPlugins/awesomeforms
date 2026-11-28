<?php
/**
 * Reads Elementor Pro forms and their submissions without ever writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

/**
 * @phpstan-type Field array{id: string, type: string, label: string, required: bool, options: list<string>, multiple: bool, placeholder: string, html: string}
 * @phpstan-type Target array{name: string, type: string, target: string, options: list<string>}
 * @phpstan-type Out array{type: string, label: string, name: string, required?: bool, placeholder?: string, options?: list<string>, settings?: array<string, string>}
 * @phpstan-type Page array{title: ?string, fields: list<array<string, mixed>>}
 * @phpstan-type Group array{post: int, element: string, entries: int, name: string}
 * @phpstan-type Structure array{source_ref: string, title: string, description: ?string, pages: list<Page>, expected: array{responses: int, files: int, fields: array<string, int>}, notes: Notes, map: array<string, Target>}
 * @phpstan-type Notes array{kept: list<string>, degraded: list<array<string, string>>, dropped: list<array<string, string>>}
 */
class Elementor_Source implements Source, Post_Scoped {

	const SOURCE = 'elementor';

	const WIDGET = 'form';

	const SNAPSHOT_META = '__elementor_forms_snapshot';

	const SLOT_MASK = 0x0FFFFFFF;

	const HASHED_FLAG = 0x10000000;

	const POST_SHIFT = 29;

	const UPLOADS = '/elementor/forms';

	/**
	 * Elementor field type => AwesomeFor.ms type, for fields taken over as is.
	 *
	 * @var array<string, string>
	 */
	const SAME = array(
		'text'     => 'text',
		'email'    => 'email',
		'textarea' => 'textarea',
		'url'      => 'url',
		'tel'      => 'phone',
		'number'   => 'number',
		'date'     => 'date',
		'radio'    => 'radio',
		'checkbox' => 'checkbox',
		'select'   => 'select',
		'upload'   => 'file',
		'hidden'   => 'hidden',
	);

	const SKIPPED = array( 'honeypot', 'recaptcha', 'recaptcha_v3' );

	const DROPPED_SETTINGS = array(
		'form_name',
		'form_fields',
		'submit_actions',
		'success_message',
		'error_message',
		'required_field_message',
		'invalid_message',
		'server_message',
		'redirect_to',
		'email_to',
		'email_subject',
		'email_content',
		'email_from',
		'email_from_name',
		'email_reply_to',
		'email_to_2',
		'email_subject_2',
		'email_content_2',
		'email_from_2',
		'email_from_name_2',
		'email_reply_to_2',
		'webhooks',
	);

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var int|null
	 */
	private $scope = null;

	/**
	 * @var array<int, array<string, array<string, mixed>>>
	 */
	private $widgets = array();

	/**
	 * @var array<int, Structure>
	 */
	private $structures = array();

	/**
	 * @param \wpdb|null $db Database handle; the tests pass a fake.
	 */
	public function __construct( $db = null ) {
		/** @var \wpdb $wpdb */
		global $wpdb;
		$this->db = null !== $db ? $db : $wpdb;
	}

	public function id(): string {
		return self::SOURCE;
	}

	public function label(): string {
		return 'Elementor Pro';
	}

	public function needle(): string {
		return '"widgetType":"' . self::WIDGET . '"';
	}

	public function scope_to_post( int $post_id ): void {
		$this->scope = $post_id;
	}

	public function replace_in_content( string $content, int $form_id, string $replacement ): string {
		return $content;
	}

	public function replace_in_layout( string $layout, int $form_id, string $replacement ): string {
		if ( false === strpos( $layout, $this->needle() ) ) {
			return $layout;
		}

		$pair = $this->pair( $form_id );

		if ( null === $pair || ( null !== $this->scope && $this->scope !== $pair['post'] ) ) {
			return $layout;
		}

		return Switchover::replace_widgets(
			$layout,
			function ( array $element ) use ( $pair ) {
				return self::WIDGET === Cast::string( $element['widgetType'] ?? '' ) && Cast::string( $element['id'] ?? '' ) === $pair['element'];
			},
			$replacement,
			self::DROPPED_SETTINGS
		);
	}

	public function available(): bool {
		$table = $this->db->prefix . 'e_submissions';

		return PHP_INT_SIZE >= 8 && $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Every form widget found in a layout, plus every form that received submissions, even when its widget is gone.
	 *
	 * @return list<array{id: int, name: string, entries: int}>
	 */
	public function forms(): array {
		/** @var array<string, Group> $groups */
		$groups = array();

		foreach ( $this->widget_posts() as $post ) {
			foreach ( array_keys( $this->widgets_in( $post ) ) as $element ) {
				$groups[ $post . ':' . $element ] = array(
					'post'    => $post,
					'element' => (string) $element,
					'entries' => 0,
					'name'    => '',
				);
			}
		}

		foreach ( $this->submission_groups() as $row ) {
			$key = $row['post'] . ':' . $row['element'];

			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'post'    => $row['post'],
					'element' => $row['element'],
					'entries' => 0,
					'name'    => '',
				);
			}
			$groups[ $key ]['entries'] = $row['entries'];
			$groups[ $key ]['name']    = $row['name'];
		}

		$forms = array();
		foreach ( $this->sorted( $groups ) as $group ) {
			$widget  = $this->widgets_in( $group['post'] )[ $group['element'] ] ?? null;
			$name    = null !== $widget && '' !== self::widget_name( $widget ) ? self::widget_name( $widget ) : $group['name'];
			$title   = $this->post_title( $group['post'] );
			$forms[] = array(
				'id'      => $this->id_of( $group['post'], $group['element'] ),
				'name'    => $this->text( ( '' !== $name ? $name : 'Elementor form' ) . ' (' . $title . ')' ),
				'entries' => $group['entries'],
			);
		}

		return $forms;
	}

	public function site_ref(): string {
		return Cast::string( wp_parse_url( home_url(), PHP_URL_HOST ) ) . ':';
	}

	/**
	 * @return Structure
	 */
	public function structure( int $form_id ): array {
		if ( isset( $this->structures[ $form_id ] ) ) {
			return $this->structures[ $form_id ];
		}

		$pair     = $this->pair( $form_id );
		$post     = null !== $pair ? $pair['post'] : 0;
		$element  = null !== $pair ? $pair['element'] : '';
		$widget   = null !== $pair ? ( $this->widgets_in( $post )[ $element ] ?? null ) : null;
		$snapshot = null !== $pair ? $this->snapshot( $post, $element ) : null;
		$notes    = array(
			'kept'     => array(),
			'degraded' => array(),
			'dropped'  => array(),
		);

		if ( null !== $widget ) {
			$fields = $this->widget_fields( $widget );
			$this->action_notes( $widget, $notes );
		} else {
			$fields              = null !== $snapshot ? $snapshot['fields'] : array();
			$notes['degraded'][] = array(
				'field' => __( 'Form structure', 'awesomeforms' ),
				'how'   => null !== $snapshot
					? __( 'The form is no longer in an Elementor layout: its fields come from the snapshot Elementor kept at the last submission.', 'awesomeforms' )
					: __( 'The form is no longer in an Elementor layout and Elementor kept no snapshot of it: every value is kept in a hidden field.', 'awesomeforms' ),
			);
		}

		$names = array();
		$map   = array();
		$pages = array();
		$page  = array(
			'title'  => null,
			'fields' => array(),
		);

		foreach ( $fields as $field ) {
			if ( 'step' === $field['type'] ) {
				if ( array() !== $page['fields'] ) {
					$pages[] = $page;
				}
				$page = array(
					'title'  => '' === $field['label'] ? null : $field['label'],
					'fields' => array(),
				);
				continue;
			}

			$converted = $this->convert( $field, $notes, $names );

			if ( null === $converted ) {
				continue;
			}

			$page['fields'][] = $converted['field'];

			if ( null !== $converted['target'] ) {
				$map[ (string) $field['id'] ] = array(
					'name'    => $converted['field']['name'],
					'type'    => $field['type'],
					'target'  => $converted['target'],
					'options' => $converted['field']['options'] ?? array(),
				);
			}
		}

		$extra = null !== $pair ? array_values( array_diff( $this->value_keys( $post, $element ), array_map( 'strval', array_keys( $map ) ) ) ) : array();
		sort( $extra );

		foreach ( $extra as $key ) {
			$name                 = $this->unique_name( $key, $names );
			$label                = $this->snapshot_label( $snapshot, $key );
			$page['fields'][]     = array(
				'type'  => 'hidden',
				'label' => '' === $label ? mb_substr( $key, 0, 500 ) : $label,
				'name'  => $name,
			);
			$map[ (string) $key ] = array(
				'name'    => $name,
				'type'    => 'legacy',
				'target'  => 'hidden',
				'options' => array(),
			);
		}

		if ( array() !== $extra ) {
			$notes['degraded'][] = array(
				'field' => __( 'Fields removed from the form', 'awesomeforms' ),
				/* translators: %d: number of fields. */
				'how'   => sprintf( _n( '%d value was sent to a field that no longer exists in the form: it is kept in a hidden field.', '%d values were sent to fields that no longer exist in the form: they are kept in hidden fields.', count( $extra ), 'awesomeforms' ), count( $extra ) ),
			);
		}

		if ( array() !== $page['fields'] || array() === $pages ) {
			$pages[] = $page;
		}

		$title = null !== $widget && '' !== self::widget_name( $widget ) ? self::widget_name( $widget ) : ( null !== $snapshot ? $snapshot['name'] : '' );

		if ( '' === trim( $title ) ) {
			$title = (string) $this->db->get_var( $this->db->prepare( "SELECT form_name FROM {$this->db->prefix}e_submissions WHERE post_id = %d AND element_id = BINARY %s ORDER BY id DESC LIMIT 1", $post, $element ) );
		}

		$structure = array(
			'source_ref'  => $this->site_ref() . self::SOURCE . ':' . $post . ':' . $element,
			'title'       => mb_substr( Cast::filled( $this->text( $title ), __( 'Imported form', 'awesomeforms' ) ), 0, 190 ),
			'description' => null,
			'pages'       => $this->ensure_fields( $pages ),
			'expected'    => null !== $pair ? $this->expected( $post, $element, $map ) : array(
				'responses' => 0,
				'files'     => 0,
				'fields'    => array(),
			),
			'notes'       => $notes,
			'map'         => $map,
		);

		$this->structures[ $form_id ] = $structure;

		return $structure;
	}

	/**
	 * Submissions after a given id, as import payloads keyed by AwesomeFor.ms field names.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries( int $form_id, int $after_id, int $limit ): array {
		$structure = $this->structure( $form_id );
		$pair      = $this->pair( $form_id );

		if ( null === $pair ) {
			return array();
		}

		$rows = (array) $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->db->prefix}e_submissions WHERE post_id = %d AND element_id = BINARY %s AND id > %d ORDER BY id LIMIT %d",
				$pair['post'],
				$pair['element'],
				$after_id,
				$limit
			),
			ARRAY_A
		);

		if ( array() === $rows ) {
			return array();
		}

		$ids     = array_values( array_map( array( Cast::class, 'int' ), wp_list_pluck( $rows, 'id' ) ) );
		$values  = $this->values_of( $ids );
		$actions = $this->actions_of( $ids );
		$entries = array();

		foreach ( $rows as $row ) {
			$id    = Cast::int( $row['id'] ?? null );
			$own   = $values[ $id ] ?? array();
			$data  = array();
			$files = array();
			/** @var array<string, string> $raws */
			$raws = array();

			foreach ( $own as $value_row ) {
				$key   = Cast::string( $value_row['key'] ?? null );
				$value = Cast::string( $value_row['value'] ?? null );

				if ( isset( $structure['map'][ $key ] ) && ( ! isset( $raws[ $key ] ) || ( '' === $raws[ $key ] && '' !== $value ) ) ) {
					$raws[ $key ] = $value;
				}
			}

			foreach ( $raws as $key => $raw ) {
				$target = $structure['map'][ $key ];

				if ( 'file' === $target['target'] ) {
					$files = array_merge( $files, $this->file_refs( $id, (string) $key, $target['name'], $raw ) );
					continue;
				}

				$data[ $target['name'] ] = self::value( $target, $raw );
			}

			$entries[] = array(
				'source_ref'   => (string) $id,
				'submitted_at' => self::date_of( Cast::map( $row ) ),
				'data'         => $data,
				'raw'          => array(
					'submission' => $row,
					'values'     => $own,
					'actions'    => $actions[ $id ] ?? array(),
				),
				'status'       => self::status_of( Cast::map( $row ) ),
				'ip'           => false !== filter_var( $row['user_ip'] ?? null, FILTER_VALIDATE_IP ) ? $row['user_ip'] : null,
				'files'        => $files,
			);
		}

		return $entries;
	}

	/**
	 * @param list<string> $siblings
	 */
	public static function id_for( int $post, string $element, array $siblings = array() ): int {
		if ( 1 === preg_match( '/^[0-9a-f]{7}$/', $element ) ) {
			return ( $post << self::POST_SHIFT ) | (int) hexdec( $element );
		}

		$slots = self::hashed_slots( array_values( array_merge( $siblings, array( $element ) ) ) );

		return ( $post << self::POST_SHIFT ) | self::HASHED_FLAG | $slots[ $element ];
	}

	/**
	 * Hashed element ids get a stable slot inside their post; a clash moves the later one to the next free slot.
	 *
	 * @param list<string> $elements
	 * @return array<string, int>
	 */
	public static function hashed_slots( array $elements ): array {
		$elements = array_values( array_unique( array_filter( $elements, array( __CLASS__, 'is_hashed' ) ) ) );
		sort( $elements, SORT_STRING );
		$used  = array();
		$slots = array();

		foreach ( $elements as $element ) {
			$slot = crc32( $element ) & self::SLOT_MASK;
			while ( isset( $used[ $slot ] ) ) {
				++$slot;
				$slot &= self::SLOT_MASK;
			}
			$used[ $slot ]     = true;
			$slots[ $element ] = $slot;
		}

		return $slots;
	}

	public static function is_hashed( string $element ): bool {
		return 1 !== preg_match( '/^[0-9a-f]{7}$/', $element );
	}

	/**
	 * @return array{post: int, hashed: bool, slot: int}
	 */
	public static function split_id( int $id ): array {
		return array(
			'post'   => $id >> self::POST_SHIFT,
			'hashed' => (bool) ( $id & self::HASHED_FLAG ),
			'slot'   => $id & self::SLOT_MASK,
		);
	}

	/**
	 * Checked options are stored joined by ", ": options holding a comma stay whole.
	 *
	 * @param list<string> $options
	 * @return list<string>
	 */
	public static function split_choices( string $raw, array $options ): array {
		$tokens = explode( ', ', $raw );
		$values = array();
		$count  = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$take = 1;
			for ( $j = $count; $j > $i + 1; $j-- ) {
				if ( in_array( implode( ', ', array_slice( $tokens, $i, $j - $i ) ), $options, true ) ) {
					$take = $j - $i;
					break;
				}
			}
			$value = implode( ', ', array_slice( $tokens, $i, $take ) );
			$i    += $take - 1;

			if ( '' !== $value ) {
				$values[] = $value;
			}
		}

		return array() !== $values ? $values : ( '' === $raw ? array() : array( $raw ) );
	}

	/**
	 * Option lines are "label" or "label|value"; the value is what a submission holds.
	 *
	 * @param list<string> $lines
	 * @return list<string>
	 */
	public static function option_values( array $lines ): array {
		$options = array();

		foreach ( $lines as $line ) {
			$parts = explode( '|', trim( $line ) );
			$value = trim( end( $parts ) );

			if ( '' !== $value && ! in_array( $value, $options, true ) ) {
				$options[] = mb_substr( $value, 0, 500 );
			}
		}

		return $options;
	}

	/**
	 * The address of each uploaded file a submission lists in one field: Elementor joins them with " , ".
	 *
	 * @return list<string>
	 */
	public static function file_urls( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', explode( ' , ', $raw ) ), array( __CLASS__, 'not_empty' ) ) );
	}

	/**
	 * @param string $value Candidate.
	 */
	private static function not_empty( string $value ): bool {
		return '' !== $value;
	}

	/**
	 * Where an upload sits on disk, derived from its address so a moved site still finds it; null when the address is not ours.
	 */
	public static function local_path( string $url, string $base_url, string $base_dir ): ?string {
		$relative = null;
		$uploads  = strpos( $url, '/wp-content/uploads/' );
		$own      = strpos( $url, self::UPLOADS . '/' );

		if ( '' !== $base_url && 0 === strpos( $url, rtrim( $base_url, '/' ) . '/' ) ) {
			$relative = substr( $url, strlen( rtrim( $base_url, '/' ) ) + 1 );
		} elseif ( false !== $uploads ) {
			$relative = substr( $url, $uploads + strlen( '/wp-content/uploads/' ) );
		} elseif ( false !== $own ) {
			$relative = ltrim( substr( $url, $own ), '/' );
		}

		if ( null === $relative ) {
			return null;
		}

		$relative = rawurldecode( Cast::string( strtok( Cast::string( $relative ), '?#' ) ) );

		if ( '' === $relative || in_array( '..', explode( '/', str_replace( '\\', '/', $relative ) ), true ) ) {
			return null;
		}

		return rtrim( $base_dir, '/\\' ) . '/' . $relative;
	}

	/**
	 * @param Target $target
	 * @return string|list<string>
	 */
	public static function value( array $target, string $raw ) {
		if ( 'checkbox' === $target['target'] ) {
			return self::split_choices( $raw, $target['options'] );
		}

		return $raw;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function date_of( array $row ): string {
		foreach ( array( 'created_at_gmt', 'updated_at_gmt', 'created_at' ) as $column ) {
			$time = strtotime( Cast::string( $row[ $column ] ?? '' ) . ' UTC' );

			if ( false !== $time && $time > 315532800 ) {
				return gmdate( 'c', $time );
			}
		}

		return gmdate( 'c', 0 );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function status_of( array $row ): string {
		$status = trim( Cast::string( $row['status'] ?? '' ) );

		return '' === $status || 'new' === $status ? 'complete' : mb_substr( $status, 0, 64 );
	}

	/**
	 * Elementor leaves out of the saved settings whatever still has its default value.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function widget_name( array $settings ): string {
		return trim( Cast::string( $settings['form_name'] ?? 'New Form' ) );
	}

	/**
	 * @return list<array<string, string>>
	 */
	public static function default_fields(): array {
		return array(
			array(
				'custom_id'   => 'name',
				'field_type'  => 'text',
				'field_label' => 'Name',
				'placeholder' => 'Name',
			),
			array(
				'custom_id'   => 'email',
				'field_type'  => 'email',
				'required'    => 'true',
				'field_label' => 'Email',
				'placeholder' => 'Email',
			),
			array(
				'custom_id'   => 'message',
				'field_type'  => 'textarea',
				'field_label' => 'Message',
				'placeholder' => 'Message',
			),
		);
	}

	public function entry_count( int $form_id ): int {
		$pair = $this->pair( $form_id );

		return null !== $pair ? Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}e_submissions WHERE post_id = %d AND element_id = BINARY %s", $pair['post'], $pair['element'] ) ) ) : 0;
	}

	/**
	 * @return array{post: int, element: string}|null
	 */
	private function pair( int $form_id ): ?array {
		$parts = self::split_id( $form_id );

		if ( $parts['post'] <= 0 ) {
			return null;
		}

		if ( ! $parts['hashed'] ) {
			return array(
				'post'    => $parts['post'],
				'element' => sprintf( '%07x', $parts['slot'] ),
			);
		}

		foreach ( self::hashed_slots( $this->elements_of( $parts['post'] ) ) as $element => $slot ) {
			if ( $slot === $parts['slot'] ) {
				return array(
					'post'    => $parts['post'],
					'element' => (string) $element,
				);
			}
		}

		return null;
	}

	private function id_of( int $post, string $element ): int {
		return self::id_for( $post, $element, self::is_hashed( $element ) ? $this->elements_of( $post ) : array() );
	}

	/**
	 * @return list<string>
	 */
	private function elements_of( int $post ): array {
		$elements = array_map( 'strval', array_keys( $this->widgets_in( $post ) ) );

		foreach ( (array) $this->db->get_col( $this->db->prepare( "SELECT DISTINCT BINARY element_id FROM {$this->db->prefix}e_submissions WHERE post_id = %d", $post ) ) as $element ) {
			$elements[] = Cast::string( $element );
		}

		return array_values( array_unique( $elements ) );
	}

	/**
	 * @param array<string, Group> $groups
	 * @return list<Group>
	 */
	private function sorted( array $groups ): array {
		uasort(
			$groups,
			function ( array $a, array $b ): int {
				return $a['post'] === $b['post'] ? strcmp( $a['element'], $b['element'] ) : $a['post'] - $b['post'];
			}
		);

		return array_values( $groups );
	}

	/**
	 * @return list<int>
	 */
	private function widget_posts(): array {
		$like = '%' . $this->db->esc_like( $this->needle() ) . '%';

		return array_map(
			array( Cast::class, 'int' ),
			(array) $this->db->get_col(
				$this->db->prepare(
					"SELECT DISTINCT m.post_id FROM {$this->db->postmeta} m
					JOIN {$this->db->posts} p ON p.ID = m.post_id
					WHERE m.meta_key = '_elementor_data' AND m.meta_value LIKE %s
					AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft', 'inherit', 'trash')
					ORDER BY m.post_id",
					$like
				)
			)
		);
	}

	/**
	 * The form widgets of one post, keyed by element id, with their settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function widgets_in( int $post ): array {
		if ( isset( $this->widgets[ $post ] ) ) {
			return $this->widgets[ $post ];
		}

		$tree  = json_decode( Cast::string( get_post_meta( $post, '_elementor_data', true ) ), true );
		$found = array();

		if ( is_array( $tree ) ) {
			self::collect_widgets( $tree, $found );
		}

		$this->widgets[ $post ] = $found;

		return $found;
	}

	/**
	 * @param array<mixed>                        $elements
	 * @param array<string, array<string, mixed>> $found
	 */
	private static function collect_widgets( array $elements, array &$found ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( self::WIDGET === ( $element['widgetType'] ?? '' ) && isset( $element['id'] ) ) {
				$found[ Cast::string( $element['id'] ) ] = Cast::map( $element['settings'] ?? null );
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::collect_widgets( $element['elements'], $found );
			}
		}
	}

	/**
	 * @return list<Group>
	 */
	private function submission_groups(): array {
		$rows = (array) $this->db->get_results(
			"SELECT post_id, BINARY element_id AS element_id, COUNT(*) AS entries, MAX(form_name) AS form_name
			FROM {$this->db->prefix}e_submissions GROUP BY post_id, BINARY element_id ORDER BY post_id",
			ARRAY_A
		);

		return array_map(
			function ( $row ): array {
				return array(
					'post'    => Cast::int( $row['post_id'] ?? null ),
					'element' => Cast::string( $row['element_id'] ?? null ),
					'entries' => Cast::int( $row['entries'] ?? null ),
					'name'    => Cast::string( $row['form_name'] ?? null ),
				);
			},
			$rows
		);
	}

	private function post_title( int $post ): string {
		$title = function_exists( 'get_the_title' ) ? get_the_title( $post ) : '';

		return '' === $title ? 'post ' . $post : $title;
	}

	/**
	 * @return array{name: string, fields: list<Field>}|null
	 */
	private function snapshot( int $post, string $element ): ?array {
		$forms = json_decode( Cast::string( get_post_meta( $post, self::SNAPSHOT_META, true ) ), true );

		foreach ( Cast::array( $forms ) as $form ) {
			if ( is_array( $form ) && Cast::string( $form['id'] ?? '' ) === $element ) {
				$fields = array();

				foreach ( Cast::array( $form['fields'] ?? null ) as $field ) {
					if ( ! is_array( $field ) || ! isset( $field['id'] ) ) {
						continue;
					}
					$fields[] = array(
						'id'          => Cast::string( $field['id'] ),
						'type'        => Cast::string( $field['type'] ?? 'text' ),
						'label'       => $this->text( $field['label'] ?? '' ),
						'required'    => false,
						'options'     => array_map( array( Cast::class, 'string' ), Cast::list( $field['options'] ?? null ) ),
						'multiple'    => ! empty( $field['is_multiple'] ),
						'placeholder' => '',
						'html'        => '',
					);
				}

				return array(
					'name'   => Cast::string( $form['name'] ?? '' ),
					'fields' => $fields,
				);
			}
		}

		return null;
	}

	/**
	 * @param array{name: string, fields: list<Field>}|null $snapshot
	 */
	private function snapshot_label( ?array $snapshot, string $key ): string {
		foreach ( null !== $snapshot ? $snapshot['fields'] : array() as $field ) {
			if ( $field['id'] === $key ) {
				return mb_substr( $field['label'], 0, 500 );
			}
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return list<Field>
	 */
	private function widget_fields( array $settings ): array {
		$fields = array();
		$seen   = array();

		foreach ( Cast::array( $settings['form_fields'] ?? self::default_fields() ) as $index => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$id = Cast::string( $item['custom_id'] ?? '' );
			$id = '' === $id ? 'field_' . Cast::string( $item['_id'] ?? $index ) : $id;

			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;

			$fields[] = array(
				'id'          => $id,
				'type'        => Cast::string( $item['field_type'] ?? 'text' ),
				'label'       => $this->text( $item['field_label'] ?? '' ),
				'required'    => 'true' === Cast::string( $item['required'] ?? '' ),
				'options'     => self::lines( Cast::string( $item['field_options'] ?? '' ) ),
				'multiple'    => 'true' === Cast::string( $item['allow_multiple'] ?? '' ),
				'placeholder' => $this->text( $item['placeholder'] ?? '' ),
				'html'        => Cast::string( $item['field_html'] ?? '' ),
			);
		}

		return $fields;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param Notes                $notes
	 */
	private function action_notes( array $settings, array &$notes ): void {
		foreach ( Cast::list( $settings['submit_actions'] ?? array( 'email' ) ) as $action ) {
			$action = Cast::string( $action );

			if ( '' === $action || 'save-to-database' === $action ) {
				continue;
			}

			$notes['dropped'][] = array(
				'feature' => $action,
				'detail'  => __( 'This Elementor submit action is not taken over: set up notifications and integrations on AwesomeFor.ms.', 'awesomeforms' ),
			);
		}
	}

	/**
	 * @param Field               $field
	 * @param Notes               $notes
	 * @param array<string, true> $names
	 * @return array{field: Out, target: string|null}|null
	 */
	private function convert( array $field, array &$notes, array &$names ): ?array {
		$type  = $field['type'];
		$label = '' === $field['label'] ? $field['id'] : mb_substr( $field['label'], 0, 500 );

		if ( in_array( $type, self::SKIPPED, true ) ) {
			return null;
		}

		if ( 'html' === $type ) {
			$text = $this->text( $field['html'] );

			return '' === $text ? null : array(
				'field'  => array(
					'type'     => 'heading',
					'label'    => mb_substr( $text, 0, 120 ),
					'name'     => $this->unique_name( $field['id'], $names ),
					'settings' => array( 'content' => mb_substr( $text, 0, 5000 ) ),
				),
				'target' => null,
			);
		}

		$target = self::SAME[ $type ] ?? 'text';
		$base   = array(
			'label'    => $label,
			'name'     => $this->unique_name( $field['id'], $names ),
			'required' => $field['required'],
			'type'     => $target,
		);

		if ( '' !== $field['placeholder'] && ! in_array( $target, array( 'radio', 'checkbox', 'select', 'file', 'hidden' ), true ) ) {
			$base['placeholder'] = mb_substr( $field['placeholder'], 0, 500 );
		}

		if ( 'select' === $type && $field['multiple'] ) {
			$target              = 'checkbox';
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'The multiple-choice list is shown as checkboxes.', 'awesomeforms' ),
			);
		} elseif ( ! isset( self::SAME[ $type ] ) ) {
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'Kept as a text field.', 'awesomeforms' ),
			);
		} elseif ( ! in_array( $label, $notes['kept'], true ) ) {
			$notes['kept'][] = $label;
		}

		$base['type'] = $target;

		if ( in_array( $target, array( 'radio', 'checkbox', 'select' ), true ) ) {
			$base['options'] = self::option_values( $field['options'] );

			if ( $this->has_labels( $field['options'] ) ) {
				$notes['degraded'][] = array(
					'field' => $label,
					'how'   => __( 'The choices keep the value Elementor stored, not the label shown to visitors.', 'awesomeforms' ),
				);
			}
		}

		return array(
			'field'  => $base,
			'target' => $target,
		);
	}

	/**
	 * @return list<string>
	 */
	private static function lines( string $text ): array {
		$lines = preg_split( '/\r\n|\n|\r/', $text );

		return false === $lines ? array() : $lines;
	}

	/**
	 * @param list<string> $lines
	 */
	private function has_labels( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( false !== strpos( $line, '|' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, true> $names
	 */
	private function unique_name( string $key, array &$names ): string {
		$base = mb_substr( Cast::string( preg_replace( '/[^\p{L}\p{M}\p{N}_-]/u', '_', $key ) ), 0, 56 );
		$base = '' === $base ? 'champ' : $base;
		$name = $base;

		$i = 2;
		while ( isset( $names[ strtolower( $name ) ] ) ) {
			$name = $base . '_' . $i;
			++$i;
		}
		$names[ strtolower( $name ) ] = true;

		return $name;
	}

	/**
	 * Keys under which the submissions of the form stored a value, whatever the form says today.
	 *
	 * @return list<string>
	 */
	private function value_keys( int $post, string $element ): array {
		return array_map(
			array( Cast::class, 'string' ),
			(array) $this->db->get_col(
				$this->db->prepare(
					"SELECT DISTINCT BINARY v.`key` FROM {$this->db->prefix}e_submissions_values v
					JOIN {$this->db->prefix}e_submissions s ON s.id = v.submission_id
					WHERE s.post_id = %d AND s.element_id = BINARY %s AND v.`key` IS NOT NULL AND v.`key` <> ''",
					$post,
					$element
				)
			)
		);
	}

	/**
	 * Counted straight from the source tables, independently of the conversion above.
	 *
	 * @param array<string, Target> $map
	 * @return array{responses: int, files: int, fields: array<string, int>}
	 */
	private function expected( int $post, string $element, array $map ): array {
		$rows = (array) $this->db->get_results(
			$this->db->prepare(
				"SELECT BINARY v.`key` AS k, COUNT(DISTINCT v.submission_id) AS filled FROM {$this->db->prefix}e_submissions_values v
				JOIN {$this->db->prefix}e_submissions s ON s.id = v.submission_id
				WHERE s.post_id = %d AND s.element_id = BINARY %s AND v.value IS NOT NULL AND v.value <> ''
				GROUP BY BINARY v.`key`",
				$post,
				$element
			),
			ARRAY_A
		);

		$filled = array();
		foreach ( $rows as $row ) {
			$filled[ Cast::string( $row['k'] ?? null ) ] = Cast::int( $row['filled'] ?? null );
		}

		$fields = array();
		$files  = array();
		foreach ( $map as $key => $target ) {
			if ( 'file' === $target['target'] ) {
				$files[] = (string) $key;
				continue;
			}
			if ( ! empty( $filled[ (string) $key ] ) ) {
				$fields[ $target['name'] ] = $filled[ (string) $key ];
			}
		}

		return array(
			'responses' => $this->entry_count_of( $post, $element ),
			'files'     => $this->uploads_count( $post, $element, $files ),
			'fields'    => $fields,
		);
	}

	private function entry_count_of( int $post, string $element ): int {
		return Cast::int( $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->db->prefix}e_submissions WHERE post_id = %d AND element_id = BINARY %s", $post, $element ) ) );
	}

	/**
	 * @param list<string> $keys Upload fields.
	 */
	private function uploads_count( int $post, string $element, array $keys ): int {
		if ( array() === $keys ) {
			return 0;
		}

		$count = 0;
		$last  = 0;

		do {
			$rows = (array) $this->db->get_results(
				$this->db->prepare(
					"SELECT v.id, BINARY v.`key` AS k, v.value FROM {$this->db->prefix}e_submissions_values v
					JOIN {$this->db->prefix}e_submissions s ON s.id = v.submission_id
					WHERE s.post_id = %d AND s.element_id = BINARY %s AND v.id > %d ORDER BY v.id LIMIT 1000",
					$post,
					$element,
					$last
				),
				ARRAY_A
			);

			foreach ( $rows as $row ) {
				$last = Cast::int( $row['id'] ?? null );
				if ( in_array( Cast::string( $row['k'] ?? null ), $keys, true ) ) {
					$count += count( self::file_urls( Cast::string( $row['value'] ?? null ) ) );
				}
			}
					$fetched = count( $rows );
		} while ( 1000 === $fetched );

		return $count;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function values_of( array $ids ): array {
		$rows = (array) $this->db->get_results(
			"SELECT id, submission_id, `key`, value FROM {$this->db->prefix}e_submissions_values WHERE submission_id IN (" . implode( ',', $ids ) . ') ORDER BY id',
			ARRAY_A
		);
		$by   = array();

		foreach ( $rows as $row ) {
			$by[ Cast::int( $row['submission_id'] ?? null ) ][] = Cast::map( $row );
		}

		return $by;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function actions_of( array $ids ): array {
		$table = $this->db->prefix . 'e_submissions_actions_log';

		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}

		$by = array();
		foreach ( (array) $this->db->get_results( "SELECT * FROM $table WHERE submission_id IN (" . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ) as $row ) {
			$by[ Cast::int( $row['submission_id'] ?? null ) ][] = Cast::map( $row );
		}

		return $by;
	}

	/**
	 * @return list<array{field: string, attachment: int, source_ref: string, path: ?string, name: string}>
	 */
	private function file_refs( int $submission, string $key, string $field, string $raw ): array {
		$uploads = wp_upload_dir();
		$refs    = array();

		foreach ( self::file_urls( $raw ) as $index => $url ) {
			$path   = $this->resolve( $url, $uploads );
			$refs[] = array(
				'field'      => $field,
				'attachment' => 0,
				'source_ref' => 'elementor:' . $submission . ':' . substr( md5( $key ), 0, 8 ) . ':' . $index,
				'path'       => $path,
				'name'       => wp_basename( Cast::string( strtok( rawurldecode( $url ), '?#' ) ) ),
			);
		}

		return $refs;
	}

	/**
	 * @param array<string, mixed> $uploads
	 */
	private function resolve( string $url, array $uploads ): ?string {
		$base = Cast::string( $uploads['basedir'] ?? '' );
		$path = self::local_path( $url, Cast::string( $uploads['baseurl'] ?? '' ), $base );

		if ( null === $path ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor Pro's own filter.
		$moved = Cast::string( apply_filters( 'elementor_pro/forms/upload_path', $base . self::UPLOADS ) ) . '/' . wp_basename( $path );

		if ( ! is_readable( $path ) && false !== strpos( $url, self::UPLOADS . '/' ) && is_readable( $moved ) ) {
			$path = $moved;
		}

		$real = realpath( $path );
		if ( false === $real ) {
			return $path;
		}

		foreach ( array( $base, dirname( $moved ) ) as $root ) {
			$root = realpath( $root );
			if ( false !== $root && 0 === strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * @param list<Page> $pages
	 * @return list<Page>
	 */
	private function ensure_fields( array $pages ): array {
		foreach ( $pages as $index => $page ) {
			if ( array() === $page['fields'] ) {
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

		return trim( Cast::string( preg_replace( '/\s+/u', ' ', $value ) ) );
	}
}
