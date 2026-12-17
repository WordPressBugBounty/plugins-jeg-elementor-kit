<?php
/**
 * Contact Form 7 View Class
 *
 * @package jeg-kit
 * @author Jegtheme
 * @since 1.0.0
 */

namespace Jeg\Elementor_Kit\Elements\Views;

/**
 * Class Contact_Form_7_View
 *
 * @package Jeg\Elementor_Kit\Elements\Views
 */
class Contact_Form_7_View extends View_Abstract {
	/**
	 * Build block content
	 */
	public function build_content() {
		$output = null;

		if ( function_exists( 'wpcf7' ) ) {
			$form_id = intval( $this->attribute['sg_setting_contact_form'] );

			if ( class_exists( 'SitePress' ) ) {
				$form_id = apply_filters( 'wpml_object_id', $form_id, 'wpcf7_contact_form', true );
			}

			$form    = get_post( $form_id );

			if ( $form && 'wpcf7_contact_form' === $form->post_type ) {
				$form_html = do_shortcode( '[contact-form-7 id="' . $form_id . '"]' );
				// Core restores &#91;/&#93; after shortcode callbacks, including Elementor's cache callback.
				// Use hexadecimal entities so later shortcode passes keep field values literal.
				$form_html = str_replace( array( '[', ']', '&#91;', '&#93;' ), array( '&#x5B;', '&#x5D;', '&#x5B;', '&#x5D;' ), $form_html );
				$output    = $this->render_wrapper( 'contact-form-7', $form_html );
			}
		}

		return $output;
	}
}
