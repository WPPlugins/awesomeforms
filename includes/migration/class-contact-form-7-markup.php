<?php
/**
 * Finds a Contact Form 7 form in shortcodes, blocks and Elementor widgets, and replaces it.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

class Contact_Form_7_Markup {

	const BLOCK = 'contact-form-7\/contact-form-selector';

	const HASH_MIN = 7;

	/**
	 * @param array{id: int, hash: string, title: string, old_id: int} $form
	 * @param callable(string): bool                                   $exists Whether another form answers to this id or hash.
	 */
	public static function replace( string $content, array $form, string $replacement, callable $exists ): string {
		if ( false === stripos( $content, 'contact-form' ) ) {
			return $content;
		}

		$block = '<!-- wp:shortcode -->' . $replacement . '<!-- /wp:shortcode -->';

		$content = (string) preg_replace_callback(
			'/<!--\s+wp:' . self::BLOCK . '\s*(\{[^}]*\})?\s*-->.*?<!--\s+\/wp:' . self::BLOCK . '\s*-->|<!--\s+wp:' . self::BLOCK . '\s*(\{[^}]*\})?\s*\/-->/s',
			function ( array $found ) use ( $form, $block, $exists ): string {
				$json  = '' !== ( $found[1] ?? '' ) ? $found[1] : ( $found[2] ?? '' );
				$attrs = '' === $json ? array() : Cast::map( json_decode( $json, true ) );
				$ids   = array_values(
					array_filter(
						array( Cast::string( $attrs['hash'] ?? '' ), Cast::string( $attrs['id'] ?? '' ) ),
						function ( string $id ): bool {
							return '' !== $id;
						}
					)
				);

				return self::matches( $form, $ids, Cast::string( $attrs['title'] ?? '' ), $exists ) ? $block : $found[0];
			},
			$content
		);

		return (string) preg_replace_callback(
			'/\[(contact-form-7|contact-form)\b((?:[^\]"\']|"[^"]*"|\'[^\']*\')*)\]/',
			function ( array $found ) use ( $form, $replacement, $exists ): string {
				return self::shortcode_matches( $found[1], $found[2], $form, $exists ) ? $replacement : $found[0];
			},
			$content
		);
	}

	/**
	 * @param array{id: int, hash: string, title: string, old_id: int} $form
	 */
	private static function shortcode_matches( string $code, string $arguments, array $form, callable $exists ): bool {
		if ( 'contact-form' === $code ) {
			return $form['old_id'] > 0 && 1 === preg_match( '/^\s*(\d+)\b/', $arguments, $number ) && (int) $number[1] === $form['old_id'];
		}

		$attrs = array();
		if ( preg_match_all( '/(\w+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', $arguments, $pairs, PREG_SET_ORDER ) ) {
			foreach ( $pairs as $pair ) {
				$attrs[ strtolower( $pair[1] ) ] = html_entity_decode( ( $pair[4] ?? '' ) . ( $pair[3] ?? '' ) . ( $pair[2] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}

		$id = trim( $attrs['id'] ?? '' );

		return self::matches( $form, '' === $id ? array() : array( $id ), trim( $attrs['title'] ?? '' ), $exists );
	}

	/**
	 * Contact Form 7 looks the form up by hash, then by id, then by title.
	 *
	 * @param array{id: int, hash: string, title: string, old_id: int} $form
	 * @param list<string>                                             $ids
	 */
	private static function matches( array $form, array $ids, string $title, callable $exists ): bool {
		$resolved = false;

		foreach ( $ids as $id ) {
			if ( strlen( $id ) >= self::HASH_MIN && '' !== $form['hash'] && 0 === strpos( $form['hash'], $id ) ) {
				return true;
			}
			if ( ctype_digit( $id ) && (int) $id === $form['id'] ) {
				return true;
			}
			$resolved = $resolved || $exists( $id );
		}

		return ! $resolved && '' !== $title && $title === $form['title'];
	}

	/**
	 * Shortcode and text editor widgets: the form's shortcode inside them is replaced, the rest of their content stays.
	 *
	 * @param array{id: int, hash: string, title: string, old_id: int} $form
	 */
	public static function replace_layout( string $layout, array $form, string $replacement, callable $exists ): string {
		$tree = json_decode( $layout, true );

		if ( ! is_array( $tree ) ) {
			return $layout;
		}

		$changed = false;
		$tree    = self::walk( $tree, $form, $replacement, $exists, $changed );

		return $changed ? Cast::string( wp_json_encode( $tree ) ) : $layout;
	}

	/**
	 * @param array<mixed>                                             $elements
	 * @param array{id: int, hash: string, title: string, old_id: int} $form
	 * @return array<mixed>
	 */
	private static function walk( array $elements, array $form, string $replacement, callable $exists, bool &$changed ): array {
		$settings_by_widget = array(
			'shortcode'   => 'shortcode',
			'text-editor' => 'editor',
		);

		foreach ( $elements as $index => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$widget   = Cast::string( $element['widgetType'] ?? '' );
			$key      = $settings_by_widget[ $widget ] ?? null;
			$settings = Cast::map( $element['settings'] ?? null );

			if ( null !== $key && isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$before = $settings[ $key ];
				$after  = self::replace( $before, $form, $replacement, $exists );

				if ( $after !== $before ) {
					$settings[ $key ]    = $after;
					$element['settings'] = $settings;
					$changed             = true;
				}
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$element['elements'] = self::walk( $element['elements'], $form, $replacement, $exists, $changed );
			}

			$elements[ $index ] = $element;
		}

		return $elements;
	}
}
