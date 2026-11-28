<?php
/**
 * Replaces a source plugin's forms with their AwesomeFor.ms copy in posts, blocks and Elementor
 * layouts, keeping what it replaced so the change can be undone.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;
use AwesomeForms\Embed;

defined( 'ABSPATH' ) || exit;

class Switchover {

	const BACKUP = '_awesomeforms_switchover';

	const STATUSES = array( 'publish', 'private', 'draft', 'future', 'pending' );

	/**
	 * @var Source
	 */
	private $source;

	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @param \wpdb|null $db Database handle; the tests pass a fake.
	 */
	public function __construct( Source $source, $db = null ) {
		/** @var \wpdb $wpdb */
		global $wpdb;
		$this->source = $source;
		$this->db     = null !== $db ? $db : $wpdb;
	}

	/**
	 * Posts that show the source form, with whether they were switched.
	 *
	 * @return list<array{id: int, title: string, edit: string, switched: bool}>
	 */
	public function usages( int $form_id ): array {
		$like    = '%' . $this->db->esc_like( $this->source->needle() ) . '%';
		$escaped = '%' . $this->db->esc_like( substr( (string) wp_json_encode( $this->source->needle() ), 1, -1 ) ) . '%';
		$posts   = $this->db->get_results(
			$this->db->prepare(
				"SELECT DISTINCT p.ID FROM {$this->db->posts} p
				LEFT JOIN {$this->db->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_elementor_data', %s)
				WHERE p.post_status IN ('" . implode( "','", self::STATUSES ) . "')
				AND p.post_type NOT IN ('revision', 'nav_menu_item')
				AND (p.post_content LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s)
				ORDER BY p.ID",
				self::BACKUP,
				$like,
				$like,
				$escaped
			)
		);

		$found = array();
		foreach ( (array) $posts as $row ) {
			$id       = Cast::int( $row->ID );
			$backup   = $this->backup( $id );
			$switched = isset( Cast::array( $backup['forms'] ?? null )[ $form_id ] );
			$content  = Cast::string( get_post_field( 'post_content', $id ) );
			$layout   = Cast::string( get_post_meta( $id, '_elementor_data', true ) );

			if ( $switched || $this->shows( $id, $content, $layout, $form_id ) ) {
				$found[] = array(
					'id'       => $id,
					'title'    => get_the_title( $id ),
					'edit'     => Cast::string( get_edit_post_link( $id, 'raw' ) ),
					'switched' => $switched,
				);
			}
		}

		return $found;
	}

	/**
	 * @return int Number of posts changed.
	 */
	public function switch_form( int $form_id, string $uuid ): int {
		$changed = 0;

		foreach ( $this->usages( $form_id ) as $usage ) {
			if ( $usage['switched'] ) {
				continue;
			}

			$id      = $usage['id'];
			$content = Cast::string( get_post_field( 'post_content', $id ) );
			$layout  = Cast::string( get_post_meta( $id, '_elementor_data', true ) );
			$backup  = $this->backup( $id );

			if ( ! isset( $backup['content'] ) ) {
				$backup['content'] = $content;
				$backup['layout']  = $layout;
			}
			$forms             = Cast::array( $backup['forms'] ?? null );
			$forms[ $form_id ] = $uuid;
			$backup['forms']   = $forms;
			update_post_meta( $id, self::BACKUP, wp_slash( wp_json_encode( $backup ) ) );

			$this->scope( $id );
			$new_content = $this->source->replace_in_content( $content, $form_id, self::shortcode( $uuid ) );
			if ( $new_content !== $content ) {
				wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => wp_slash( $new_content ),
					)
				);
			}

			$new_layout = '' === $layout ? $layout : $this->source->replace_in_layout( $layout, $form_id, self::shortcode( $uuid ) );
			if ( $new_layout !== $layout ) {
				update_post_meta( $id, '_elementor_data', wp_slash( $new_layout ) );
				delete_post_meta( $id, '_elementor_element_cache' );
			}

			++$changed;
		}

		$this->clear_page_builder_cache();

		return $changed;
	}

	/**
	 * Puts back the posts as they were before their first switch, for every form switched on them.
	 *
	 * @return int Number of posts restored.
	 */
	public function undo( int $form_id ): int {
		$restored = 0;

		foreach ( $this->switched_posts() as $id ) {
			$backup = $this->backup( $id );

			if ( ! isset( Cast::array( $backup['forms'] ?? null )[ $form_id ] ) ) {
				continue;
			}

			$layout = Cast::string( $backup['layout'] ?? '' );

			wp_update_post(
				array(
					'ID'           => $id,
					'post_content' => wp_slash( Cast::string( $backup['content'] ?? '' ) ),
				)
			);

			if ( '' !== $layout ) {
				update_post_meta( $id, '_elementor_data', wp_slash( $layout ) );
				delete_post_meta( $id, '_elementor_element_cache' );
			}

			delete_post_meta( $id, self::BACKUP );
			++$restored;
		}

		$this->clear_page_builder_cache();

		return $restored;
	}

	public static function shortcode( string $uuid ): string {
		return '[' . Embed::SHORTCODE . ' id="' . $uuid . '"]';
	}

	private function scope( int $post_id ): void {
		if ( $this->source instanceof Post_Scoped ) {
			$this->source->scope_to_post( $post_id );
		}
	}

	private function shows( int $post_id, string $content, string $layout, int $form_id ): bool {
		$this->scope( $post_id );

		return $this->source->replace_in_content( $content, $form_id, 'x' ) !== $content
			|| ( '' !== $layout && $this->source->replace_in_layout( $layout, $form_id, 'x' ) !== $layout );
	}

	/**
	 * Elementor widgets matched by $matches become shortcode widgets that keep their id and
	 * styling, without the settings listed in $drop.
	 *
	 * @param callable(array<string, mixed>): bool $matches
	 * @param list<string>                         $drop
	 */
	public static function replace_widgets( string $layout, callable $matches, string $replacement, array $drop ): string {
		$tree = json_decode( $layout, true );
		if ( ! is_array( $tree ) ) {
			return $layout;
		}

		$changed = false;
		$tree    = self::walk( $tree, $matches, $replacement, $drop, $changed );

		return $changed ? (string) wp_json_encode( $tree ) : $layout;
	}

	/**
	 * @param array<mixed>  $elements
	 * @param list<string>  $drop
	 * @param-out bool      $changed
	 * @return array<mixed>
	 */
	private static function walk( array $elements, callable $matches, string $replacement, array $drop, bool &$changed ): array {
		foreach ( $elements as $index => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( $matches( $element ) ) {
				$settings              = array_diff_key( Cast::array( $element['settings'] ?? array() ), array_flip( $drop ) );
				$settings['shortcode'] = $replacement;
				$element['widgetType'] = 'shortcode';
				$element['settings']   = $settings;
				$changed               = true;
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$element['elements'] = self::walk( $element['elements'], $matches, $replacement, $drop, $changed );
			}

			$elements[ $index ] = $element;
		}

		return $elements;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function backup( int $id ): array {
		$backup = json_decode( Cast::string( get_post_meta( $id, self::BACKUP, true ) ), true );

		return is_array( $backup ) ? Cast::map( $backup ) : array( 'forms' => array() );
	}

	/**
	 * @return list<int>
	 */
	private function switched_posts(): array {
		return array_map( array( Cast::class, 'int' ), (array) $this->db->get_col( $this->db->prepare( "SELECT post_id FROM {$this->db->postmeta} WHERE meta_key = %s", self::BACKUP ) ) );
	}

	private function clear_page_builder_cache(): void {
		$plugin = class_exists( '\Elementor\Plugin' ) ? \Elementor\Plugin::$instance : null;

		if ( null !== $plugin && is_object( $plugin->files_manager ) && method_exists( $plugin->files_manager, 'clear_cache' ) ) {
			$plugin->files_manager->clear_cache();
		}
	}
}
