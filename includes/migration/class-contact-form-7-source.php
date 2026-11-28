<?php
/**
 * Reads Contact Form 7 forms, and the entries Flamingo or CFDB7 saved for them, without ever writing to them.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

/**
 * @phpstan-type Entry array{name: string, kind: string, option: string|null, companion: string|null}
 * @phpstan-type Notes array{kept: list<string>, degraded: list<array<string, string>>, dropped: list<array<string, string>>}
 * @phpstan-type Scan array{keys: array<string, string>, files: array<string, int>, counts: array<string, int>, unreadable: int}
 * @phpstan-type Owned array{forms: list<int>, terms: array<int, list<int>>, all: list<int>}
 * @phpstan-type Layout array{title: string, pages: list<array<string, mixed>>, map: array<string, Entry>, expected: array<string, mixed>, notes: Notes}
 */
class Contact_Form_7_Source implements Source {

	const SOURCE = 'contact_form_7';

	const POST_TYPE = 'wpcf7_contact_form';

	const UNASSIGNED = 0;

	const CFDB7_OFFSET = 1000000000000;

	const MAX_BYTES = 200000;

	const CACHE = 'awesomeforms_cf7_layout_';

	const STATUSES = "'publish','draft','pending','private','future'";

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @var Contact_Form_7_Flamingo
	 */
	private $flamingo;

	/**
	 * @var Contact_Form_7_Cfdb7
	 */
	private $cfdb7;

	/**
	 * @var Owned|null
	 */
	private $owned = null;

	/**
	 * @var array<int, Layout>
	 */
	private $layouts = array();

	/**
	 * @var array<string, bool>
	 */
	private $present = array();

	public function __construct( ?\wpdb $db = null ) {
		global $wpdb;
		assert( $wpdb instanceof \wpdb );
		$this->db       = $db ?? $wpdb;
		$this->flamingo = new Contact_Form_7_Flamingo( $this->db );
		$this->cfdb7    = new Contact_Form_7_Cfdb7( $this->db );
	}

	public function id(): string {
		return self::SOURCE;
	}

	public function label(): string {
		return 'Contact Form 7';
	}

	public function needle(): string {
		return 'contact-form';
	}

	public function available(): bool {
		return null !== $this->db->get_var( $this->db->prepare( "SELECT ID FROM {$this->db->posts} WHERE post_type = %s LIMIT 1", self::POST_TYPE ) )
			|| $this->has( 'flamingo' )
			|| $this->has( 'cfdb7' );
	}

	/**
	 * The forms, and one extra entry for the saved entries no remaining form owns.
	 *
	 * @return list<array{id: int, name: string, entries: int}>
	 */
	public function forms(): array {
		$forms = array();

		foreach ( $this->form_rows() as $row ) {
			$id      = Cast::int( $row['ID'] );
			$forms[] = array(
				'id'      => $id,
				'name'    => $this->title( $row['post_title'], $id ),
				'entries' => $this->count( $id ),
			);
		}

		$loose = $this->count( self::UNASSIGNED );
		if ( $loose > 0 ) {
			$forms[] = array(
				'id'      => self::UNASSIGNED,
				'name'    => $this->loose_title(),
				'entries' => $loose,
			);
		}

		return $forms;
	}

	public function site_ref(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . self::SOURCE . ':';
	}

	public function structure( int $form_id ): array {
		$layout = $this->build( $form_id );

		$this->layouts[ $form_id ] = $layout;
		set_transient( self::CACHE . $form_id, $layout, 12 * 3600 );

		return array(
			'source_ref'  => $this->site_ref() . $form_id,
			'title'       => $layout['title'],
			'description' => null,
			'pages'       => $layout['pages'],
			'expected'    => $layout['expected'],
			'notes'       => $layout['notes'],
		);
	}

	public function entries( int $form_id, int $after_id, int $limit ): array {
		$layout  = $this->layout( $form_id );
		$scope   = $this->scope( $form_id );
		$entries = array();

		if ( $after_id < self::CFDB7_OFFSET && $this->has( 'flamingo' ) ) {
			foreach ( $this->flamingo->messages( $scope, $after_id, $limit ) as $message ) {
				$entries[] = $this->flamingo_entry( $message, $layout['map'] );
			}
		}

		$left = $limit - count( $entries );
		if ( $left > 0 && $this->has( 'cfdb7' ) ) {
			foreach ( $this->cfdb7->submissions( $scope, max( 0, $after_id - self::CFDB7_OFFSET ), $left ) as $submission ) {
				$entries[] = $this->cfdb7_entry( $submission, $layout['map'] );
			}
		}

		return $entries;
	}

	public function replace_in_content( string $content, int $form_id, string $replacement ): string {
		$form = $this->identity( $form_id );

		return null === $form ? $content : Contact_Form_7_Markup::replace( $content, $form, $replacement, array( $this, 'answers_to' ) );
	}

	public function replace_in_layout( string $layout, int $form_id, string $replacement ): string {
		$form = $this->identity( $form_id );

		if ( null === $form || false === stripos( $layout, 'contact-form' ) ) {
			return $layout;
		}

		return Contact_Form_7_Markup::replace_layout( $layout, $form, $replacement, array( $this, 'answers_to' ) );
	}

	/**
	 * Whether an id or hash given in a shortcode belongs to some Contact Form 7 form.
	 */
	public function answers_to( string $id ): bool {
		if ( ctype_digit( $id ) ) {
			return null !== $this->db->get_var( $this->db->prepare( "SELECT ID FROM {$this->db->posts} WHERE ID = %d AND post_type = %s", (int) $id, self::POST_TYPE ) );
		}

		return null !== $this->db->get_var(
			$this->db->prepare(
				"SELECT m.post_id FROM {$this->db->postmeta} m JOIN {$this->db->posts} p ON p.ID = m.post_id WHERE p.post_type = %s AND m.meta_key = '_hash' AND m.meta_value LIKE %s LIMIT 1",
				self::POST_TYPE,
				$this->db->esc_like( $id ) . '%'
			)
		);
	}

	/**
	 * @param mixed $value
	 */
	public static function filled( $value, bool $zero_is_empty = false ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::filled( $item ) ) {
					return true;
				}
			}

			return false;
		}

		$value = Cast::string( $value );

		return '' !== $value && ! ( $zero_is_empty && '0' === $value );
	}

	/**
	 * @param mixed $value
	 */
	public static function flat( $value ): string {
		if ( is_array( $value ) ) {
			return implode( ', ', array_filter( array_map( array( __CLASS__, 'flat' ), $value ), array( __CLASS__, 'not_blank' ) ) );
		}

		return Cast::string( $value );
	}

	private static function not_blank( string $text ): bool {
		return '' !== $text;
	}

	/**
	 * @param array<string, bool> $taken Names already used in the form, lower-cased; the new one is added.
	 */
	public static function unique_name( string $label, array &$taken ): string {
		$base = (string) preg_replace( '/[^\p{L}\p{M}\p{N}_-]/u', '_', $label );
		$base = mb_substr( '' === $base ? 'champ' : $base, 0, 56 );
		$name = $base;
		$n    = 1;

		while ( isset( $taken[ mb_strtolower( $name ) ] ) ) {
			++$n;
			$name = $base . '_' . $n;
		}

		$taken[ mb_strtolower( $name ) ] = true;

		return $name;
	}

	public static function flamingo_status( string $status ): string {
		switch ( $status ) {
			case 'publish':
				return 'complete';
			case Contact_Form_7_Flamingo::SPAM:
				return 'spam';
			case 'trash':
				return 'trashed';
			default:
				return mb_substr( $status, 0, 64 );
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function form_rows(): array {
		return Cast::rows(
			$this->db->get_results(
				$this->db->prepare( "SELECT ID, post_title, post_name FROM {$this->db->posts} WHERE post_type = %s AND post_status IN (" . self::STATUSES . ') ORDER BY ID', self::POST_TYPE ),
				ARRAY_A
			)
		);
	}

	private function has( string $backend ): bool {
		if ( ! isset( $this->present[ $backend ] ) ) {
			$this->present[ $backend ] = 'flamingo' === $backend ? $this->flamingo->available() : $this->cfdb7->available();
		}

		return $this->present[ $backend ];
	}

	/**
	 * @param mixed $title
	 */
	private function title( $title, int $id ): string {
		$text = trim( html_entity_decode( wp_strip_all_tags( Cast::string( $title ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return '' === $text ? '#' . $id : mb_substr( $text, 0, 255 );
	}

	private function loose_title(): string {
		return __( 'Entries without a Contact Form 7 form', 'awesomeforms' );
	}

	/**
	 * Forms and the Flamingo channel terms each one owns; a term shared by two forms goes to the first.
	 *
	 * @return Owned
	 */
	private function owned(): array {
		if ( null !== $this->owned ) {
			return $this->owned;
		}

		$owned    = array(
			'forms' => array(),
			'terms' => array(),
			'all'   => array(),
		);
		$rows     = $this->form_rows();
		$channels = $this->has( 'flamingo' ) ? $this->flamingo->channels() : array(
			'by_term' => array(),
			'by_slug' => array(),
		);
		$linked   = $this->linked_channels( $rows );

		foreach ( $rows as $row ) {
			$id    = Cast::int( $row['ID'] );
			$terms = array();

			if ( isset( $linked[ $id ], $channels['by_term'][ $linked[ $id ] ] ) ) {
				$terms[] = $channels['by_term'][ $linked[ $id ] ];
			}
			if ( isset( $channels['by_slug'][ Cast::string( $row['post_name'] ) ] ) ) {
				$terms[] = $channels['by_slug'][ Cast::string( $row['post_name'] ) ];
			}

			$terms                 = array_values( array_diff( array_unique( $terms ), $owned['all'] ) );
			$owned['forms'][]      = $id;
			$owned['terms'][ $id ] = $terms;
			$owned['all']          = array_merge( $owned['all'], $terms );
		}

		$this->owned = $owned;

		return $owned;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array<int, int> Form id => channel term id that Contact Form 7 recorded.
	 */
	private function linked_channels( array $rows ): array {
		$linked = array();

		if ( array() === $rows ) {
			return $linked;
		}

		$ids = implode( ',', array_map( array( Cast::class, 'int' ), wp_list_pluck( $rows, 'ID' ) ) );

		foreach ( Cast::rows( $this->db->get_results( "SELECT post_id, meta_value FROM {$this->db->postmeta} WHERE meta_key = '_flamingo' AND post_id IN ($ids)", ARRAY_A ) ) as $meta ) {
			$value = maybe_unserialize( Cast::string( $meta['meta_value'] ) );
			if ( is_array( $value ) && ! empty( $value['channel'] ) ) {
				$linked[ Cast::int( $meta['post_id'] ) ] = Cast::int( $value['channel'] );
			}
		}

		return $linked;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function scope( int $form_id ): array {
		$owned = $this->owned();

		if ( self::UNASSIGNED === $form_id ) {
			return array(
				'unassigned' => true,
				'owned'      => $owned['all'],
				'forms'      => $owned['forms'],
			);
		}

		return array(
			'form'  => $form_id,
			'terms' => $owned['terms'][ $form_id ] ?? array(),
		);
	}

	/**
	 * @param array<string, mixed> $scope
	 */
	private function total( array $scope ): int {
		return ( $this->has( 'flamingo' ) ? $this->flamingo->count( $scope ) : 0 ) + ( $this->has( 'cfdb7' ) ? $this->cfdb7->count( $scope ) : 0 );
	}

	private function count( int $form_id ): int {
		return $this->total( $this->scope( $form_id ) );
	}

	/**
	 * @return Layout
	 */
	private function layout( int $form_id ): array {
		if ( isset( $this->layouts[ $form_id ] ) ) {
			return $this->layouts[ $form_id ];
		}

		$cached = get_transient( self::CACHE . $form_id );

		/** @var Layout|false $cached */
		$this->layouts[ $form_id ] = is_array( $cached ) && isset( $cached['map'] ) ? $cached : $this->build( $form_id );

		return $this->layouts[ $form_id ];
	}

	/**
	 * @return array{id: int, hash: string, title: string, old_id: int}|null
	 */
	private function identity( int $form_id ): ?array {
		if ( self::UNASSIGNED === $form_id ) {
			return null;
		}

		$row = Cast::map( $this->db->get_row( $this->db->prepare( "SELECT ID, post_title FROM {$this->db->posts} WHERE ID = %d AND post_type = %s", $form_id, self::POST_TYPE ), ARRAY_A ) );

		if ( array() === $row ) {
			return null;
		}

		return array(
			'id'     => $form_id,
			'hash'   => Cast::string( $this->db->get_var( $this->db->prepare( "SELECT meta_value FROM {$this->db->postmeta} WHERE post_id = %d AND meta_key = '_hash'", $form_id ) ) ),
			'title'  => trim( Cast::string( $row['post_title'] ) ),
			'old_id' => Cast::int( $this->db->get_var( $this->db->prepare( "SELECT meta_value FROM {$this->db->postmeta} WHERE post_id = %d AND meta_key = '_old_cf7_unit_id'", $form_id ) ) ),
		);
	}

	/**
	 * @return Layout
	 */
	private function build( int $form_id ): array {
		$scope  = $this->scope( $form_id );
		$title  = $this->loose_title();
		$parsed = array(
			'fields' => array(),
			'notes'  => array(
				'degraded' => array(),
				'dropped'  => array(),
			),
		);

		if ( self::UNASSIGNED !== $form_id ) {
			$row    = Cast::map( $this->db->get_row( $this->db->prepare( "SELECT ID, post_title FROM {$this->db->posts} WHERE ID = %d AND post_type = %s", $form_id, self::POST_TYPE ), ARRAY_A ) );
			$title  = $this->title( $row['post_title'] ?? '', $form_id );
			$parsed = Contact_Form_7_Template::fields( Cast::string( $this->db->get_var( $this->db->prepare( "SELECT meta_value FROM {$this->db->postmeta} WHERE post_id = %d AND meta_key = '_form'", $form_id ) ) ) );
		}

		$declared = array();
		$zero     = array();
		foreach ( $parsed['fields'] as $field ) {
			$key        = Contact_Form_7_Template::key( Cast::string( $field['name'] ) );
			$declared[] = $key;
			if ( 'accept' === $field['kind'] ) {
				$zero[] = $key;
			}
		}

		$flamingo_keys = $this->has( 'flamingo' ) ? $this->flamingo->keys( $scope ) : array();
		$scan          = $this->has( 'cfdb7' ) ? $this->cfdb7->scan( $scope, $zero ) : array(
			'keys'       => array(),
			'files'      => array(),
			'counts'     => array(),
			'unreadable' => 0,
		);
		$candidates    = array_values( array_unique( array_merge( $declared, $flamingo_keys, array_map( 'strval', array_keys( $scan['keys'] ) ) ) ) );
		$counts        = $this->has( 'flamingo' ) ? $this->flamingo->counts( $scope, $candidates, $zero ) : array();

		foreach ( $scan['counts'] as $key => $count ) {
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + $count;
		}

		$notes = array(
			'kept'     => array(),
			'degraded' => $parsed['notes']['degraded'],
			'dropped'  => $parsed['notes']['dropped'],
		);
		$built = $this->assemble( $parsed['fields'], $candidates, $scan, $counts, $notes );

		$this->backend_notes( $scope, $scan, $notes, $form_id );

		return array(
			'title'    => $title,
			'pages'    => array(
				array(
					'title'  => null,
					'fields' => $built['fields'] ? $built['fields'] : array( $this->placeholder( $title ) ),
				),
			),
			'map'      => $built['map'],
			'expected' => array(
				'responses' => $this->total( $scope ),
				'files'     => array_sum( $scan['files'] ),
				'fields'    => $built['counted'],
			),
			'notes'    => $notes,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function placeholder( string $title ): array {
		return array(
			'type'     => 'heading',
			'label'    => mb_substr( $title, 0, 120 ),
			'name'     => 'section_0',
			'settings' => array( 'title' => mb_substr( $title, 0, 500 ) ),
		);
	}

	/**
	 * The fields of the form, then one field for each saved value the form no longer declares.
	 *
	 * @param list<array<string, mixed>> $declared
	 * @param list<string>               $candidates
	 * @param Scan                       $scan
	 * @param array<string, int>         $counts
	 * @param Notes                      $notes
	 * @return array{fields: list<array<string, mixed>>, map: array<string, Entry>, counted: array<string, int>}
	 */
	private function assemble( array $declared, array $candidates, array $scan, array $counts, array &$notes ): array {
		$fields  = array();
		$map     = array();
		$taken   = array();
		$degrade = array_column( $notes['degraded'], 'field' );

		foreach ( $declared as $field ) {
			$label   = Cast::string( $field['label'] );
			$key     = Contact_Form_7_Template::key( Cast::string( $field['name'] ) );
			$name    = self::unique_name( Cast::string( $field['name'] ), $taken );
			$options = Cast::list( $field['options'] ?? null );
			$def     = array(
				'type'     => $field['type'],
				'label'    => $field['label'],
				'name'     => $name,
				'required' => $field['required'],
			);
			if ( isset( $field['options'] ) ) {
				$def['options'] = $field['options'];
			}

			$map[ $key ] = array(
				'name'      => $name,
				'kind'      => Cast::string( $field['kind'] ),
				'option'    => isset( $options[0] ) ? Cast::string( $options[0] ) : null,
				'companion' => null,
			);
			$fields[]    = $def;

			if ( ! in_array( $label, $degrade, true ) ) {
				$notes['kept'][] = $label;
			}

			if ( 'file' === $field['kind'] ) {
				$this->companion( $map[ $key ], $fields, $label, $counts[ $key ] ?? 0, $taken, $notes );
			}
		}

		foreach ( $candidates as $key ) {
			if ( isset( $map[ $key ] ) || '' === $key ) {
				continue;
			}

			$label = (string) ( $scan['keys'][ $key ] ?? $key );
			$name  = self::unique_name( $label, $taken );
			$file  = ! empty( $scan['files'][ $key ] );

			$map[ $key ]         = array(
				'name'      => $name,
				'kind'      => $file ? 'file' : 'legacy',
				'option'    => null,
				'companion' => null,
			);
			$fields[]            = array(
				'type'     => $file ? 'file' : 'textarea',
				'label'    => mb_substr( $label, 0, 500 ),
				'name'     => $name,
				'required' => false,
			);
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'Saved in the entries but not in the form any more: kept in a field of its own, with its value.', 'awesomeforms' ),
			);

			if ( $file ) {
				$this->companion( $map[ $key ], $fields, $label, $counts[ $key ] ?? 0, $taken, $notes );
			}
		}

		return array(
			'fields'  => $fields,
			'map'     => $map,
			'counted' => $this->counted( $map, $counts ),
		);
	}

	/**
	 * @param array<string, Entry> $map
	 * @param array<string, int>   $counts
	 * @return array<string, int>
	 */
	private function counted( array $map, array $counts ): array {
		$counted = array();

		foreach ( $map as $key => $entry ) {
			$target = 'file' === $entry['kind'] ? $entry['companion'] : $entry['name'];
			if ( null !== $target && ! empty( $counts[ $key ] ) ) {
				$counted[ $target ] = $counts[ $key ];
			}
		}

		return $counted;
	}

	/**
	 * Flamingo keeps only the name of an uploaded file: a text field holds it next to the file field.
	 *
	 * @param Entry                      $entry
	 * @param list<array<string, mixed>> $fields
	 * @param int                        $named  Values found for the field.
	 * @param array<string, bool>        $taken
	 * @param Notes                      $notes
	 */
	private function companion( array &$entry, array &$fields, string $label, int $named, array &$taken, array &$notes ): void {
		if ( $named < 1 ) {
			return;
		}

		$name                = self::unique_name( $entry['name'] . '_filename', $taken );
		$entry['companion']  = $name;
		$fields[]            = array(
			'type'     => 'text',
			'label'    => mb_substr( $label . ' (' . __( 'file name', 'awesomeforms' ) . ')', 0, 500 ),
			'name'     => $name,
			'required' => false,
		);
		$notes['degraded'][] = array(
			'field' => $label,
			'how'   => __( 'Only the name of the uploaded file was saved in some entries: it is kept in a text field.', 'awesomeforms' ),
		);
	}

	/**
	 * @param array<string, mixed> $scope
	 * @param Scan                 $scan
	 * @param Notes                $notes
	 */
	private function backend_notes( array $scope, array $scan, array &$notes, int $form_id ): void {
		$flamingo = $this->has( 'flamingo' );
		$cfdb7    = $this->has( 'cfdb7' );

		if ( ! $flamingo && ! $cfdb7 ) {
			$notes['dropped'][] = array(
				'feature' => __( 'Submissions', 'awesomeforms' ),
				'detail'  => __( 'Contact Form 7 does not keep submissions by itself, and neither Flamingo nor CFDB7 has data on this site: only the form was imported.', 'awesomeforms' ),
			);

			return;
		}

		if ( $flamingo && $cfdb7 && $this->total( $scope ) > 0 ) {
			$notes['degraded'][] = array(
				'field' => __( 'Flamingo and CFDB7', 'awesomeforms' ),
				'how'   => __( 'Both plugins hold entries: all of them are imported, so a submission saved by both appears twice.', 'awesomeforms' ),
			);
		}

		$statuses = $flamingo ? $this->flamingo->statuses( $scope ) : array();
		$spam     = $statuses[ Contact_Form_7_Flamingo::SPAM ] ?? 0;
		$trash    = $statuses['trash'] ?? 0;

		if ( $spam > 0 || $trash > 0 ) {
			$notes['degraded'][] = array(
				'field' => __( 'Spam and trash', 'awesomeforms' ),
				/* translators: 1: number of spam messages, 2: number of trashed messages. */
				'how'   => sprintf( __( '%1$d spam and %2$d trashed Flamingo messages are imported too, with the status "spam" or "trashed".', 'awesomeforms' ), $spam, $trash ),
			);
		}

		if ( $scan['unreadable'] > 0 ) {
			$notes['degraded'][] = array(
				'field' => __( 'Unreadable CFDB7 entries', 'awesomeforms' ),
				/* translators: %d: number of entries. */
				'how'   => sprintf( __( '%d CFDB7 entries could not be read back: their saved text is kept as is in the original data of each response.', 'awesomeforms' ), $scan['unreadable'] ),
			);
		}

		if ( self::UNASSIGNED === $form_id ) {
			$notes['degraded'][] = array(
				'field' => $this->loose_title(),
				'how'   => __( 'Entries saved for a form that was deleted, or that Flamingo did not tie to a form (comments and users included): all kept, every value in a field of its own.', 'awesomeforms' ),
			);
		}
	}

	/**
	 * @param array{id: int, post: array<string, mixed>, fields: array<string, mixed>, metas: array<string, mixed>, channels: list<string>, names: list<string>} $message
	 * @param array<string, Entry> $map
	 * @return array<string, mixed>
	 */
	private function flamingo_entry( array $message, array $map ): array {
		$post     = $message['post'];
		$meta     = Cast::map( $message['metas']['_meta'] ?? null );
		$ip       = Cast::string( $meta['remote_ip'] ?? null );
		$date_gmt = Cast::string( $post['post_date_gmt'] ?? null );
		$gmt      = '0000-00-00 00:00:00' !== $date_gmt ? $date_gmt : get_gmt_from_date( Cast::string( $post['post_date'] ?? null ) );

		return $this->fit(
			array(
				'source_ref'   => (string) $message['id'],
				'submitted_at' => self::iso( $gmt ),
				'data'         => $this->data( $message['fields'], $map ),
				'raw'          => array(
					'source'   => 'flamingo',
					'post'     => $post,
					'names'    => $message['names'],
					'fields'   => $message['fields'],
					'metas'    => $message['metas'],
					'channels' => $message['channels'],
				),
				'status'       => self::flamingo_status( Cast::string( $post['post_status'] ?? null ) ),
				'ip'           => filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null,
				'files'        => array(),
			)
		);
	}

	/**
	 * @param array{id: int, row: array<string, mixed>, values: array<string, mixed>|null} $submission
	 * @param array<string, Entry>                                                          $map
	 * @return array<string, mixed>
	 */
	private function cfdb7_entry( array $submission, array $map ): array {
		$values = $submission['values'];
		$fields = array();
		$files  = array();
		$suffix = Contact_Form_7_Cfdb7::FILE_SUFFIX;

		foreach ( $values ?? array() as $key => $value ) {
			$key = (string) $key;

			if ( Contact_Form_7_Cfdb7::STATUS_KEY === $key ) {
				continue;
			}

			if ( strlen( $key ) > strlen( $suffix ) && substr( $key, -strlen( $suffix ) ) === $suffix ) {
				$target = $map[ Contact_Form_7_Template::key( (string) substr( $key, 0, -strlen( $suffix ) ) ) ] ?? null;
				if ( null !== $target && 'file' === $target['kind'] && is_string( $value ) && '' !== $value ) {
					$files[] = array(
						'field'      => $target['name'],
						'attachment' => 0,
						'source_ref' => 'cfdb7:' . $key,
						'path'       => Contact_Form_7_Cfdb7::file_path( $value ),
						'name'       => wp_basename( $value ),
					);
				}
				continue;
			}

			$fields[ Contact_Form_7_Template::key( $key ) ] = Contact_Form_7_Cfdb7::decode( $value );
		}

		$row       = $submission['row'];
		$form_date = Cast::string( $row['form_date'] ?? null );
		$date      = '0000-00-00 00:00:00' !== $form_date ? get_gmt_from_date( $form_date ) : '1970-01-01 00:00:00';

		return $this->fit(
			array(
				'source_ref'   => (string) ( self::CFDB7_OFFSET + $submission['id'] ),
				'submitted_at' => self::iso( $date ),
				'data'         => $this->data( $fields, $map ),
				'raw'          => array(
					'source' => 'cfdb7',
					'row'    => null === $values ? $row : array_diff_key( $row, array( 'form_value' => 1 ) ),
					'values' => $values,
				),
				'status'       => 'complete',
				'ip'           => null,
				'files'        => $files,
			)
		);
	}

	/**
	 * @param array<string, mixed> $fields Values by lower-cased field name.
	 * @param array<string, Entry> $map
	 * @return array<string, mixed>
	 */
	private function data( array $fields, array $map ): array {
		$data = array();

		foreach ( $fields as $key => $value ) {
			$target = $map[ $key ] ?? null;

			if ( null === $target ) {
				continue;
			}

			switch ( $target['kind'] ) {
				case 'multi':
					$data[ $target['name'] ] = is_array( $value ) ? array_values( array_map( array( __CLASS__, 'flat' ), $value ) ) : ( '' === Cast::string( $value ) ? array() : array( Cast::string( $value ) ) );
					break;
				case 'accept':
					$data[ $target['name'] ] = self::filled( $value, true ) ? array( (string) $target['option'] ) : array();
					break;
				case 'file':
					if ( null !== $target['companion'] ) {
						$data[ $target['companion'] ] = self::flat( $value );
					}
					break;
				default:
					$data[ $target['name'] ] = self::flat( $value );
			}
		}

		return $data;
	}

	private static function iso( string $gmt ): string {
		return gmdate( 'c', (int) strtotime( $gmt . ' UTC' ) );
	}

	/**
	 * The service refuses a response over 256 KB: the original data is shortened rather than the import stopping.
	 *
	 * @param array<string, mixed> $entry
	 * @return array<string, mixed>
	 */
	private function fit( array $entry ): array {
		if ( strlen( (string) wp_json_encode( array( $entry['data'], $entry['raw'] ) ) ) <= self::MAX_BYTES ) {
			return $entry;
		}

		$entry['raw']              = Cast::map( self::shorten( $entry['raw'] ) );
		$entry['raw']['truncated'] = true;

		return $entry;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function shorten( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'shorten' ), $value );
		}

		return is_string( $value ) && mb_strlen( $value ) > 2000 ? mb_substr( $value, 0, 2000 ) : $value;
	}
}
