<?php
/**
 * A WordPress forms plugin the import can read from.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

defined( 'ABSPATH' ) || exit;

interface Source {

	/**
	 * Source name the AwesomeFor.ms import API knows (formidable, elementor, wpforms…).
	 */
	public function id(): string;

	public function label(): string;

	/**
	 * Whether the plugin's data is present on this site; it does not need to be active.
	 */
	public function available(): bool;

	/**
	 * @return list<array{id: int, name: string, entries: int}>
	 */
	public function forms(): array;

	/**
	 * The form as AwesomeFor.ms pages, the counts to reconcile against, read from the tables
	 * independently of the conversion, and the report notes.
	 *
	 * @return array{source_ref: string, title: string, description: ?string, pages: list<array<string, mixed>>, expected: array<string, mixed>, notes: array<string, mixed>}
	 */
	public function structure( int $form_id ): array;

	/**
	 * Entries with an id above $after_id, in id order, as import payloads (source_ref is the numeric id).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries( int $form_id, int $after_id, int $limit ): array;

	/**
	 * Text found in post_content or _elementor_data of every post that may show one of its forms.
	 */
	public function needle(): string;

	/**
	 * The post content with this form's shortcodes and blocks replaced; unchanged when it has none.
	 */
	public function replace_in_content( string $content, int $form_id, string $replacement ): string;

	/**
	 * The Elementor layout (JSON) with this form's widgets replaced; unchanged when it has none.
	 */
	public function replace_in_layout( string $layout, int $form_id, string $replacement ): string;
}
