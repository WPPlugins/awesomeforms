<?php
/**
 * The forms plugins the import can read from.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

defined( 'ABSPATH' ) || exit;

final class Sources {

	/**
	 * @return list<Source>
	 */
	public static function all(): array {
		return array(
			new Formidable_Source(),
			new Gravity_Forms_Source(),
			new WPForms_Source(),
			new Elementor_Source(),
			new Contact_Form_7_Source(),
		);
	}

	/**
	 * @return list<Source>
	 */
	public static function available(): array {
		return array_values(
			array_filter(
				self::all(),
				function ( Source $source ): bool {
					return $source->available();
				}
			)
		);
	}

	public static function get( string $id ): ?Source {
		foreach ( self::all() as $source ) {
			if ( $source->id() === $id ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * The source asked for when it is available here, else the first available one.
	 */
	public static function pick( string $id ): ?Source {
		$available = self::available();

		foreach ( $available as $source ) {
			if ( $source->id() === $id ) {
				return $source;
			}
		}

		return $available ? $available[0] : null;
	}
}
