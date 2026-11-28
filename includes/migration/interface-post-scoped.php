<?php
/**
 * A source whose form ids only make sense inside one post, such as an Elementor widget.
 *
 * @package AwesomeForms
 */

namespace AwesomeForms\Migration;

defined( 'ABSPATH' ) || exit;

interface Post_Scoped {

	/**
	 * Limits the next replacements to the layout of this post.
	 */
	public function scope_to_post( int $post_id ): void;
}
