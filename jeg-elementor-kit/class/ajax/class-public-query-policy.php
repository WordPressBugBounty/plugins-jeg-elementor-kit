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
		return self::normalize( $data, false );
	}

	/**
	 * Normalize public fields; only the second, server-side boundary may retain
	 * taxonomy clauses constructed by filter_wc_post_attribute().
	 *
	 * @param mixed $data Raw request envelope.
	 * @param bool  $effective Whether attributes have already crossed the request boundary.
	 * @return array|\WP_Error
	 */
	private static function normalize( $data, $effective ) {
		if ( ! is_array( $data ) || ! isset( $data['attr'] ) || ! is_array( $data['attr'] ) || ! self::valid_shape( $data ) ) {
			return self::reject();
		}

		// Validate structural/security fields before text sanitization can repair them.
		$data = wp_unslash( $data );
		$allowed = self::request_attribute_keys();
		if ( $effective ) {
			// These never come from the request: pagination and product clauses are rebuilt in PHP.
			$allowed[] = 'paged';
			$allowed[] = 'taxonomy';
		}
		$attr = array_intersect_key( $data['attr'], array_flip( $allowed ) );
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
		// Only existing slider, icon, image-size and ID-list controls accept arrays.
		$compound = array(
			'post_type', 'number_post', 'pagination_number_post',
			'include_post', 'exclude_post', 'wc_include_post', 'wc_exclude_post',
			'sg_content_excerpt_length', 'sg_content_column', 'sg_content_image_size',
			'sg_content_image_size_imagesize_size', 'pagination_icon',
			'sg_content_readmore_icon', 'sg_content_comment_icon', 'sg_content_meta_author_icon',
			'sg_content_meta_date_icon', 'sg_content_meta_category_icon', 'sg_content_icon',
		);
		if ( $effective ) {
			$compound[] = 'taxonomy';
		}
		foreach ( $attr as $key => $value ) {
			if ( ! in_array( $key, $compound, true ) && ! is_scalar( $value ) ) {
				return self::reject();
			}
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
		$data = array(
			'current_page' => $page,
			'attr'         => $attr,
		);
		$data = jeg_sanitize_array( $data );
		// The existing sanitizer converts scalars to strings; retain validated types.
		foreach ( array( 'number_post', 'pagination_number_post', 'post_offset', 'has_password' ) as $key ) {
			$data['attr'][ $key ] = $attr[ $key ];
		}
		$data['current_page'] = $page;
		return $data;
	}

	/**
	 * Revalidate effective, already unslashed attributes after widget normalization.
	 * Call only after normalize_request(); taxonomy additions here must come from PHP.
	 *
	 * @param array $attr Effective query attributes.
	 * @return array|\WP_Error
	 */
	public static function normalize_attributes( $attr ) {
		$data = self::normalize( wp_slash( array( 'current_page' => isset( $attr['paged'] ) ? $attr['paged'] : 1, 'attr' => $attr ) ), true );
		return is_wp_error( $data ) ? $data : $data['attr'];
	}

	/**
	 * Fixed public schema: query selectors and rendering controls emitted by the
	 * three widgets' get_ajax_param() methods. Never accept arbitrary WP_Query
	 * structures (date_query, taxonomy, year, monthnum, day) from the browser.
	 *
	 * @return array
	 */
	private static function request_attribute_keys() {
		return array(
			'lang',
			'post_type',
			'number_post',
			'post_offset',
			'unique_content',
			'include_post',
			'exclude_post',
			'include_category',
			'exclude_category',
			'include_author',
			'include_tag',
			'exclude_tag',
			'sort_by',
			'sg_content_postblock_type',
			'sg_content_element_order',
			'sg_content_breakpoint',
			'sg_content_image_size_imagesize_size',
			'sg_content_image_loading',
			'sg_content_image_fetchpriority',
			'sg_content_image_alt_source',
			'sg_content_image_alt',
			'sg_content_title_html_tag',
			'sg_content_category_enable',
			'sg_content_excerpt_enable',
			'sg_content_excerpt_length',
			'sg_content_excerpt_more',
			'sg_content_readmore_enable',
			'sg_content_readmore_icon',
			'sg_content_readmore_icon_position',
			'sg_content_readmore_text',
			'sg_content_comment_enable',
			'sg_content_comment_icon',
			'sg_content_comment_icon_position',
			'sg_content_meta_enable',
			'sg_content_meta_author_enable',
			'sg_content_meta_author_by_text',
			'sg_content_meta_author_icon',
			'sg_content_meta_author_icon_position',
			'sg_content_meta_date_enable',
			'sg_content_meta_date_type',
			'sg_content_meta_date_format',
			'sg_content_meta_date_format_custom',
			'sg_content_meta_date_icon',
			'sg_content_meta_date_icon_position',
			'st_category_position',
			'pagination_mode',
			'pagination_loadmore_text',
			'pagination_loading_text',
			'pagination_number_post',
			'pagination_scroll_limit',
			'pagination_icon',
			'pagination_icon_position',
			'sg_content_layout',
			'sg_content_image_enable',
			'sg_content_background_image_enable',
			'sg_content_background_image_loading',
			'sg_content_background_image_fetchpriority',
			'sg_content_icon_enable',
			'sg_content_icon',
			'sg_content_meta_category_enable',
			'sg_content_meta_category_icon',
			'sg_content_meta_position',
			'wc_include_post',
			'wc_exclude_post',
			'wc_include_category',
			'wc_exclude_category',
			'wc_include_tag',
			'wc_exclude_tag',
			'sg_content_column',
			'sg_content_show_element',
			'sg_content_show_button',
			'sg_content_sorting',
			'sg_content_image_heading',
			'sg_content_image_size',
			'sg_content_sale',
			'sg_content_percentage',
		);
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
