<?php
/**
 * Public content policy for element AJAX requests.
 *
 * @package jeg-kit
 */

namespace Jeg\Elementor_Kit\Ajax;

/**
 * Validate at the Free boundary, without restricting shared editor queries.
 *
 * This helper does not register hooks or execute content queries. Callers must
 * stop on WP_Error and enforce visibility again after effective query filters.
 */
class Public_Query_Policy {

	const MAX_POSTS = 100;
	const MAX_PAGE  = 10000;
	const MAX_IDS   = 100;

	/**
	 * Normalize the raw, slashed $_REQUEST['data'] value exactly once.
	 *
	 * Both counts become scalar integers, compatible with build_ajax_query().
	 * No widget-specific count default is invented: number_post is required;
	 * an omitted pagination count inherits it, as in the shared query library.
	 *
	 * @param mixed $data Raw request data, or null when missing.
	 * @return array|\WP_Error Normalized request envelope or rejection.
	 */
	public static function normalize_request( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['attr'] ) || ! is_array( $data['attr'] ) || ! self::valid_shape( $data ) ) {
			return self::reject();
		}

		// Validate structural/security fields before text sanitization can repair them.
		$data = wp_unslash( $data );
		$attr = $data['attr'];
		if ( ! isset( $attr['post_type'], $attr['number_post'], $data['current_page'] ) ) {
			return self::reject();
		}

		$types = is_array( $attr['post_type'] ) ? $attr['post_type'] : array( $attr['post_type'] );
		if ( empty( $types ) || count( $types ) > self::MAX_IDS ) {
			return self::reject();
		}
		foreach ( $types as $type ) {
			if ( ! self::is_allowed_post_type( $type ) ) {
				return self::reject();
			}
		}

		$page   = self::integer( $data['current_page'], 1, self::MAX_PAGE );
		$number = self::count_value( $attr['number_post'] );
		$count  = array_key_exists( 'pagination_number_post', $attr ) ? self::count_value( $attr['pagination_number_post'] ) : $number;
		$offset = array_key_exists( 'post_offset', $attr ) ? self::integer( $attr['post_offset'], 0, PHP_INT_MAX ) : 0;
		if ( false === $page || false === $number || false === $count || false === $offset || $offset > PHP_INT_MAX - ( $page * self::MAX_POSTS ) ) {
			return self::reject();
		}
		if ( array_key_exists( 'pagination_mode', $attr ) && ! in_array( $attr['pagination_mode'], array( 'disable', 'nextprev', 'loadmore', 'scrollload' ), true ) ) {
			return self::reject();
		}
		foreach ( array( 'sort_by', 'unique_content', 'lang' ) as $key ) {
			if ( array_key_exists( $key, $attr ) && ! is_string( $attr[ $key ] ) ) {
				return self::reject();
			}
		}
		foreach ( array( 'include_category', 'exclude_category', 'include_author', 'include_tag', 'exclude_tag', 'wc_include_category', 'wc_exclude_category', 'wc_include_tag', 'wc_exclude_tag' ) as $key ) {
			if ( array_key_exists( $key, $attr ) && ! is_string( $attr[ $key ] ) && ! is_int( $attr[ $key ] ) ) {
				return self::reject();
			}
		}

		foreach ( array( 'include_post', 'exclude_post', 'wc_include_post', 'wc_exclude_post' ) as $key ) {
			if ( ! array_key_exists( $key, $attr ) ) {
				continue;
			}
			$ids = self::ids( $attr[ $key ] );
			if ( false === $ids ) {
				return self::reject();
			}
			if ( in_array( $key, array( 'include_post', 'wc_include_post' ), true ) ) {
				foreach ( $ids as $id ) {
					if ( ! self::is_public_post( get_post( $id ), $types ) ) {
						return self::reject();
					}
				}
			}
			$attr[ $key ] = implode( ',', $ids );
		}

		$attr['post_type']              = is_array( $attr['post_type'] ) ? array_values( array_unique( $types ) ) : $types[0];
		$attr['post_status']            = 'publish';
		$attr['has_password']           = false;
		$attr['number_post']            = $number;
		$attr['pagination_number_post'] = $count;
		$attr['pagination_mode']        = isset( $attr['pagination_mode'] ) ? $attr['pagination_mode'] : 'disable';
		$attr['post_offset']            = $offset;
		$attr['sort_by']                = isset( $attr['sort_by'] ) ? $attr['sort_by'] : 'latest';
		$data['attr']                  = $attr;
		$data                          = jeg_sanitize_array( $data );
		// The existing sanitizer converts scalars to strings; retain validated types.
		foreach ( array( 'number_post', 'pagination_number_post', 'post_offset', 'has_password' ) as $key ) {
			$data['attr'][ $key ] = $attr[ $key ];
		}
		$data['current_page'] = $page;
		return $data;
	}

	/**
	 * Revalidate effective, already unslashed attributes after widget normalization.
	 *
	 * @param array $attr Effective query attributes.
	 * @return array|\WP_Error
	 */
	public static function normalize_attributes( $attr ) {
		$data = self::normalize_request( wp_slash( array( 'current_page' => isset( $attr['paged'] ) ? $attr['paged'] : 1, 'attr' => $attr ) ) );
		return is_wp_error( $data ) ? $data : $data['attr'];
	}

	/**
	 * Require widget eligibility AND independent WordPress public visibility.
	 *
	 * @param mixed $type Post type name.
	 * @return bool
	 */
	public static function is_allowed_post_type( $type ) {
		if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_-]+$/D', $type ) || 'any' === $type || 0 === strpos( $type, 'shop_' ) ) {
			return false;
		}
		$internal = array(
			'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'custom_css',
			'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part',
			'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face',
			'product_variation', 'custom-post-template', 'archive-template', 'elementor_library',
			'jkit-header', 'jkit-footer', 'jkit-template',
		);
		if ( in_array( $type, $internal, true ) ) {
			return false;
		}
		$object = get_post_type_object( $type );
		if ( ! $object || ! $object->public || ! ( $object->publicly_queryable || ( $object->_builtin && $object->public ) ) || ! is_post_type_viewable( $object ) ) {
			return false;
		}
		$eligible = jeg_get_enable_post_type();
		return is_array( $eligible ) && array_key_exists( $type, $eligible );
	}

	/**
	 * Reusable metadata guard for explicit IDs and the later result boundary.
	 *
	 * Product catalog visibility remains an additional WooCommerce query constraint.
	 *
	 * @param mixed $post  Post object.
	 * @param array $types Validated requested types.
	 * @return bool
	 */
	public static function is_public_post( $post, $types ) {
		return $post instanceof \WP_Post
			&& is_array( $types )
			&& in_array( $post->post_type, $types, true )
			&& self::is_allowed_post_type( $post->post_type )
			&& 'publish' === $post->post_status
			&& '' === $post->post_password;
	}

	/** Validate finite request structure before recursive WordPress sanitization. */
	private static function valid_shape( $value, $depth = 0 ) {
		if ( is_array( $value ) ) {
			if ( $depth > 8 || count( $value ) > 500 ) {
				return false;
			}
			foreach ( $value as $child ) {
				if ( ! self::valid_shape( $child, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		return is_scalar( $value ) || null === $value;
	}

	/** Strict integers: never convert malformed/negative input into a safe default. */
	private static function integer( $value, $min, $max ) {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^[0-9]+$/D', $value ) ) ) {
			return false;
		}
		return filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => $min, 'max_range' => $max ) ) );
	}

	/** Accept Elementor slider counts as well as scalar counts. */
	private static function count_value( $value ) {
		if ( is_array( $value ) ) {
			$value = isset( $value['size'] ) ? $value['size'] : null;
		}
		return self::integer( $value, 1, self::MAX_POSTS );
	}

	/** Return comma-compatible IDs; an explicit empty array is rejected. */
	private static function ids( $value ) {
		if ( '' === $value ) {
			return array(); // Existing widgets send an empty string for no ID filter.
		}
		$values = is_array( $value ) ? $value : ( is_string( $value ) ? explode( ',', $value ) : array( $value ) );
		if ( empty( $values ) || count( $values ) > self::MAX_IDS ) {
			return false;
		}
		$ids = array();
		foreach ( $values as $id ) {
			$id = self::integer( is_string( $id ) ? trim( $id ) : $id, 1, PHP_INT_MAX );
			if ( false === $id ) {
				return false;
			}
			$ids[] = $id;
		}
		return array_values( array_unique( $ids ) );
	}

	/** Use one generic response so rejection never reveals restricted metadata. */
	private static function reject() {
		return new \WP_Error( 'jkit_invalid_public_query', __( 'Invalid public content request.', 'jeg-elementor-kit' ), array( 'status' => 400 ) );
	}
}
