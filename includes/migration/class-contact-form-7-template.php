<?php
/**
 * Reads the form-tags of a Contact Form 7 template.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

use AwesomeForms\Cast;

defined( 'ABSPATH' ) || exit;

/**
 * @phpstan-type Tag array{type: string, required: bool, name: string, options: list<string>, values: list<string>, offset: int, length: int}
 */
class Contact_Form_7_Template {

	const SAME = array(
		'text'     => 'text',
		'email'    => 'email',
		'url'      => 'url',
		'tel'      => 'phone',
		'number'   => 'number',
		'range'    => 'number',
		'date'     => 'date',
		'textarea' => 'textarea',
		'select'   => 'select',
		'checkbox' => 'checkbox',
		'radio'    => 'radio',
		'hidden'   => 'hidden',
		'file'     => 'file',
	);

	const IGNORED = array( 'submit', 'recaptcha', 'turnstile', 'hcaptcha', 'captchac', 'captchar', 'count', 'response', 'reflection' );

	const CHOICES = array( 'select', 'checkbox', 'radio' );

	/**
	 * @return list<array{type: string, required: bool, name: string, options: list<string>, values: list<string>, offset: int, length: int}>
	 */
	public static function tags( string $template ): array {
		$found = array();
		$count = preg_match_all(
			'/\[(\/?)([a-zA-Z_][\w-]*)(\*?)((?:\s+(?:"[^"]*"|\'[^\']*\'|[^\s\]"\']+))*)\s*\]/',
			$template,
			$matches,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);

		if ( ! $count ) {
			return array();
		}

		foreach ( $matches as $match ) {
			if ( '' !== $match[1][0] ) {
				continue;
			}

			$attributes = $match[4][0];

			$tokens = array();
			preg_match_all( '/"([^"]*)"|\'([^\']*)\'|([^\s"\']+)/', $attributes, $parts, PREG_SET_ORDER );
			foreach ( $parts as $part ) {
				$quoted   = ! isset( $part[3] );
				$tokens[] = array(
					'quoted' => $quoted,
					'text'   => $quoted ? ( '' !== ( $part[1] ?? '' ) ? $part[1] : ( $part[2] ?? '' ) ) : $part[3],
				);
			}

			$name    = '';
			$options = array();
			$values  = array();
			foreach ( $tokens as $token ) {
				if ( $token['quoted'] ) {
					$values[] = $token['text'];
				} elseif ( '' === $name ) {
					$name = $token['text'];
				} else {
					$options[] = $token['text'];
				}
			}

			$found[] = array(
				'type'     => strtolower( $match[2][0] ),
				'required' => '*' === $match[3][0],
				'name'     => $name,
				'options'  => $options,
				'values'   => $values,
				'offset'   => $match[0][1],
				'length'   => strlen( $match[0][0] ),
			);
		}

		return $found;
	}

	/**
	 * The fields the template declares, once each, and what could not be taken over as is.
	 *
	 * @return array{fields: list<array<string, mixed>>, notes: array<string, list<array<string, string>>>}
	 */
	public static function fields( string $template ): array {
		$fields = array();
		$seen   = array();
		$notes  = array(
			'degraded' => array(),
			'dropped'  => array(),
		);

		foreach ( self::tags( $template ) as $tag ) {
			$type = $tag['type'];

			if ( in_array( $type, self::IGNORED, true ) || '' === $tag['name'] || isset( $seen[ self::key( $tag['name'] ) ] ) ) {
				continue;
			}

			$field = self::field( $template, $tag, $notes );

			$seen[ self::key( $tag['name'] ) ] = true;
			$fields[]                          = $field;
		}

		return array(
			'fields' => $fields,
			'notes'  => $notes,
		);
	}

	/**
	 * Same normalisation as sanitize_key(), which Flamingo applies to the names of its metas.
	 */
	public static function key( string $name ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $name ) );
	}

	/**
	 * @param Tag                                        $tag
	 * @param array<string, list<array<string, string>>> $notes
	 * @return array<string, mixed>
	 */
	private static function field( string $template, array $tag, array &$notes ): array {
		$type  = $tag['type'];
		$label = self::label( $template, $tag );
		$field = array(
			'name'     => $tag['name'],
			'label'    => $label,
			'required' => $tag['required'],
			'cf7'      => $type,
			'type'     => 'text',
			'kind'     => 'scalar',
		);

		if ( 'acceptance' === $type ) {
			$text             = self::paired_text( $template, $tag );
			$accepted         = '' !== $text ? mb_substr( $text, 0, 500 ) : $label;
			$field['label']   = $accepted;
			$field['type']    = 'checkbox';
			$field['kind']    = 'accept';
			$field['options'] = array( mb_substr( $accepted, 0, 500 ) );

			return $field;
		}

		if ( 'quiz' === $type ) {
			$notes['degraded'][] = array(
				'field' => $label,
				'how'   => __( 'The quiz question is kept as a text field: its answer is no longer checked.', 'awesomeforms' ),
			);

			return $field;
		}

		if ( ! isset( self::SAME[ $type ] ) ) {
			$notes['degraded'][] = array(
				'field' => $label,
				/* translators: %s: Contact Form 7 form-tag type. */
				'how'   => sprintf( __( 'The "%s" tag is not a standard Contact Form 7 field: kept as a text field.', 'awesomeforms' ), $type ),
			);

			return $field;
		}

		$field['type'] = self::SAME[ $type ];

		if ( 'file' === $type ) {
			$field['kind'] = 'file';
		}

		if ( in_array( $type, self::CHOICES, true ) ) {
			return self::choice( $field, $tag, $notes );
		}

		return $field;
	}

	/**
	 * @param array<string, mixed>                       $field
	 * @param Tag                                        $tag
	 * @param array<string, list<array<string, string>>> $notes
	 * @return array<string, mixed>
	 */
	private static function choice( array $field, array $tag, array &$notes ): array {
		$options = array();
		$values  = $tag['values'];

		if ( 'select' === $tag['type'] && in_array( 'first_as_label', $tag['options'], true ) ) {
			array_shift( $values );
		}

		foreach ( $values as $value ) {
			$parts = explode( '|', $value, 2 );
			$text  = trim( html_entity_decode( $parts[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $text && ! in_array( $text, $options, true ) ) {
				$options[] = mb_substr( $text, 0, 500 );
			}
		}

		if ( ! $options ) {
			$notes['degraded'][] = array(
				'field' => Cast::string( $field['label'] ),
				'how'   => __( 'The choices of this field are not written in the form (dynamic list): kept as a text field.', 'awesomeforms' ),
			);

			return array_merge( $field, array( 'type' => 'text' ) );
		}

		if ( 'select' === $tag['type'] && in_array( 'multiple', $tag['options'], true ) ) {
			$notes['degraded'][] = array(
				'field' => Cast::string( $field['label'] ),
				'how'   => __( 'This list accepts several choices: kept as a list of check boxes.', 'awesomeforms' ),
			);
			$field['type']       = 'checkbox';
		}

		if ( 'checkbox' === $field['type'] ) {
			$field['kind'] = 'multi';
		}

		if ( in_array( 'free_text', $tag['options'], true ) ) {
			$notes['degraded'][] = array(
				'field' => Cast::string( $field['label'] ),
				'how'   => __( 'The free text of the "other" choice is not a separate field: it stays in the original data of each response.', 'awesomeforms' ),
			);
		}

		$field['options'] = $options;

		return $field;
	}

	/**
	 * Text between a paired tag and its closing tag, such as the consent sentence of an acceptance field.
	 *
	 * @param Tag $tag
	 */
	private static function paired_text( string $template, array $tag ): string {
		$start = $tag['offset'] + $tag['length'];
		$end   = stripos( $template, '[/' . $tag['type'] . ']', $start );

		if ( false === $end ) {
			return '';
		}

		return self::text( substr( $template, $start, $end - $start ) );
	}

	/**
	 * The label around the tag, else the short line before it, else its name.
	 *
	 * @param Tag $tag
	 */
	private static function label( string $template, array $tag ): string {
		$offset = $tag['offset'];
		$open   = strripos( substr( $template, 0, $offset ), '<label' );

		if ( false !== $open && false === stripos( substr( $template, $open, $offset - $open ), '</label>' ) ) {
			$close = stripos( $template, '</label>', $offset );
			$text  = self::text( substr( $template, $open, ( false === $close ? $offset + $tag['length'] : $close ) - $open ) );

			if ( '' !== $text ) {
				return mb_substr( $text, 0, 500 );
			}
		}

		$segments = preg_split( '/<br\s*\/?>|<\/?p[^>]*>|\n/i', substr( $template, 0, $offset ) );
		foreach ( array_slice( array_reverse( false === $segments ? array() : $segments ), 0, 3 ) as $segment ) {
			$text = self::text( $segment );
			if ( '' !== $text ) {
				return mb_strlen( $text ) <= 120 ? $text : self::humanize( $tag['name'] );
			}
		}

		return self::humanize( $tag['name'] );
	}

	private static function humanize( string $name ): string {
		$text = trim( str_replace( array( '-', '_' ), ' ', $name ) );

		return '' === $text ? $name : mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
	}

	private static function text( string $html ): string {
		$html = (string) preg_replace( '/\[[^\]]*\]/', ' ', $html );
		$html = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags() would also drop script and style contents.

		return trim( (string) preg_replace( '/\s+/u', ' ', $html ) );
	}
}
