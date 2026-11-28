<?php
/**
 * Narrowing of values WordPress and the source plugins return untyped.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms;

defined( 'ABSPATH' ) || exit;

final class Cast {

	/**
	 * @param mixed $value Any value.
	 */
	public static function int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * @param mixed $value Any value.
	 */
	public static function string( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param mixed $value Any value.
	 */
	public static function bool( $value ): bool {
		return is_scalar( $value ) && (bool) $value;
	}

	/**
	 * @param mixed $value Any value.
	 * @return array<mixed>
	 */
	public static function array( $value ): array {
		return is_array( $value ) ? $value : array();
	}

	/**
	 * @param mixed $value Any value.
	 * @return array<string, mixed>
	 */
	public static function map( $value ): array {
		$map = array();

		foreach ( self::array( $value ) as $key => $item ) {
			$map[ (string) $key ] = $item;
		}

		return $map;
	}

	/**
	 * @param mixed $value Any value.
	 * @return list<mixed>
	 */
	public static function list( $value ): array {
		return array_values( self::array( $value ) );
	}

	/**
	 * The maps found in a list, anything else dropped.
	 *
	 * @param mixed $value Any value.
	 * @return list<array<string, mixed>>
	 */
	public static function rows( $value ): array {
		$rows = array();

		foreach ( self::array( $value ) as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = self::map( $row );
			}
		}

		return $rows;
	}

	public static function filled( string $value, string $fallback ): string {
		return '' === $value ? $fallback : $value;
	}
}
