<?php
/**
 * Post Comment View Class
 *
 * @package jeg-kit
 * @author Jegtheme
 * @since 1.5.0
 */

namespace Jeg\Elementor_Kit\Elements\Views;

/**
 * Class Post_Comment_View
 *
 * @package Jeg\Elementor_Kit\Elements\Views
 */
class Post_Comment_View extends View_Abstract {
	/**
	 * Build block content
	 */
	public function build_content() {
		// Use per-render closures so cleanup cannot remove another registration.
		$fields_filter = function ( $fields ) {
			return $this->custom_comment_form_fields( $fields );
		};
		$text_filter = function ( $text ) {
			return $this->protect_comment_shortcodes( $text );
		};
		$comments_filter = null;
		add_filter( 'comment_form_default_fields', $fields_filter );
		add_filter( 'comment_text', $text_filter, PHP_INT_MAX );

		if ( jeg_is_editor_elementor() ) {
			$comments_filter = function ( $open, $post_id ) {
				return array( true, $post_id );
			};
			add_filter( 'comments_open', $comments_filter, 0, 2 );
		}

		$buffer_level = ob_get_level();
		try {
			ob_start();
			comments_template();
			while ( ob_get_level() > $buffer_level + 1 ) {
				if ( ! ob_end_flush() ) {
					break;
				}
			}
			$content = ob_get_contents();
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				if ( ! ob_end_clean() ) {
					break;
				}
			}
			remove_filter( 'comment_text', $text_filter, PHP_INT_MAX );
			remove_filter( 'comment_form_default_fields', $fields_filter );
			if ( null !== $comments_filter ) {
				remove_filter( 'comments_open', $comments_filter, 0 );
			}
		}
		return $this->render_wrapper( 'post-comment', $this->protect_shortcode_html( $content ) );
	}

	/**
	 * Keep comment text from being processed as shortcodes in the widget output.
	 *
	 * @param string $text Rendered comment text.
	 * @return string
	 */
	public function protect_comment_shortcodes( $text ) {
		return $this->protect_shortcode_html( $text );
	}

	/**
	 * Custom Comment Form Fields
	 */
	public function custom_comment_form_fields( $fields ) {
		if ( isset( $fields['cookies'] ) ) {
			$commenter = wp_get_current_commenter();
			$consent   = empty( $commenter['comment_author_email'] ) ? '' : 'checked';

			$fields['cookies'] = sprintf(
				'<p class="comment-form-cookies-consent">%s %s</p>',
				sprintf(
					'<input id="wp-comment-cookies-consent" name="wp-comment-cookies-consent" type="checkbox" value="yes"%s />%s',
					$consent,
					sprintf(
						'<label for="wp-comment-cookies-consent"><span class="checkmark">%s</span></label>',
						$this->render_icon_element( $this->attribute['st_form_checkbox_icon'] )
					)
				),
				sprintf(
					'<label for="wp-comment-cookies-consent">%s</label>',
					esc_html__( 'Save my name, email, and website in this browser for the next time I comment.', 'jeg-elementor-kit' )
				)
			);
		}

		return $fields;
	}
}
