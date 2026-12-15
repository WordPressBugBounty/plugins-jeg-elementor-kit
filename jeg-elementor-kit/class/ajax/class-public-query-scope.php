<?php
/**
 * Per-call public query enforcement. No site-wide/editor query restrictions.
 *
 * @package jeg-kit
 */

namespace Jeg\Elementor_Kit\Ajax;

/** Enforce an already validated request at the SQL and result boundaries. */
class Public_Query_Scope {
	private $types;
	private $include;
	private $exclude;
	private $hidden_terms = array();
	private $product_available;
	private $limit;
	private $offset;

	/** @param array $attr Attributes returned by Public_Query_Policy. */
	public function __construct( $attr ) {
		$this->types   = (array) $attr['post_type'];
		$this->include = empty( $attr['include_post'] ) ? array() : array_map( 'intval', explode( ',', $attr['include_post'] ) );
		$this->exclude = empty( $attr['exclude_post'] ) ? array() : array_map( 'intval', explode( ',', $attr['exclude_post'] ) );
		$page = isset( $attr['paged'] ) ? (int) $attr['paged'] : 1;
		$this->limit = $page > 1 ? $attr['pagination_number_post'] : $attr['number_post'];
		$this->offset = $attr['post_offset'] + ( $page > 1 ? $attr['number_post'] + ( $page - 2 ) * $attr['pagination_number_post'] : 0 );
		$this->product_available = function_exists( 'wc_get_product_visibility_term_ids' );
		if ( in_array( 'product', $this->types, true ) && $this->product_available ) {
			$terms = wc_get_product_visibility_term_ids();
			$this->hidden_terms[] = $terms['exclude-from-catalog'];
			if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
				$this->hidden_terms[] = $terms['outofstock'];
			}
			$this->hidden_terms = array_filter( array_map( 'intval', $this->hidden_terms ) );
		}
	}

	/**
	 * Execute only this query under temporary identity-scoped hooks.
	 *
	 * The final SQL predicate survives argument filters, related/archive merges,
	 * and pre_get_posts changes. Result validation also covers cached/short-circuit
	 * responses and later result filters before the shared library caches anything.
	 *
	 * @param array $args Final shared-library arguments.
	 * @return \WP_Query
	 */
	public function query( $args ) {
		$query = new \WP_Query();
		$prepare = function ( $target ) use ( $query ) {
			if ( $target === $query ) {
				$target->set( 'suppress_filters', false );
				$target->set( 'post_type', $this->types );
				$target->set( 'post_status', 'publish' );
				$target->set( 'has_password', false );
				$target->set( 'fields', '' );
				$target->set( 'posts_per_page', $this->limit );
				$target->set( 'offset', $this->offset );
				$target->set( 'nopaging', false );
			}
		};
		$clauses = function ( $pieces, $target ) use ( $query ) {
			if ( $target === $query ) {
				// Parenthesize extension predicates so OR cannot escape our AND scope.
				$pieces['where'] = ' AND (1=1 ' . $pieces['where'] . ')' . $this->where();
				$pieces['limits'] = 'LIMIT ' . $this->offset . ', ' . $this->limit;
			}
			return $pieces;
		};
		add_action( 'pre_get_posts', $prepare, PHP_INT_MAX );
		add_filter( 'posts_clauses_request', $clauses, PHP_INT_MAX, 2 );
		try {
			$query->query( $args );
		} finally {
			remove_action( 'pre_get_posts', $prepare, PHP_INT_MAX );
			remove_filter( 'posts_clauses_request', $clauses, PHP_INT_MAX );
		}
		return $query;
	}

	/** @return string Additional SQL constraints using validated types and IDs. */
	private function where() {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $this->types ), '%s' ) );
		$where = $wpdb->prepare( " AND {$wpdb->posts}.post_type IN ($placeholders)", $this->types );
		$where .= " AND {$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_password = ''";
		if ( $this->include ) {
			$where .= " AND {$wpdb->posts}.ID IN (" . implode( ',', $this->include ) . ')';
		}
		if ( $this->exclude ) {
			$where .= " AND {$wpdb->posts}.ID NOT IN (" . implode( ',', $this->exclude ) . ')';
		}
		if ( in_array( 'product', $this->types, true ) ) {
			if ( ! $this->product_available ) {
				$where .= " AND {$wpdb->posts}.post_type <> 'product'";
			} elseif ( $this->hidden_terms ) {
				$where .= " AND ({$wpdb->posts}.post_type <> 'product' OR NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} jkit_visibility WHERE jkit_visibility.object_id = {$wpdb->posts}.ID AND jkit_visibility.term_taxonomy_id IN (" . implode( ',', $this->hidden_terms ) . ')))';
			}
		}
		return $where;
	}

	/**
	 * Validate default/Jetpack results before thumbnail caches and archive hooks.
	 *
	 * @param array $result Query result envelope.
	 * @return array
	 */
	public function results( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['result'] ) || ! is_array( $result['result'] ) ) {
			return array( 'result' => array(), 'next' => false, 'prev' => false, 'total_page' => 0 );
		}
		$posts = array();
		foreach ( $result['result'] as $post ) {
			if ( ! Public_Query_Policy::is_public_post( $post, $this->types ) ) {
				continue;
			}
			$id = (int) $post->ID;
			if ( ( $this->include && ! in_array( $id, $this->include, true ) ) || in_array( $id, $this->exclude, true ) ) {
				continue;
			}
			if ( 'product' === $post->post_type ) {
				if ( ! $this->product_available ) {
					continue;
				}
				$terms = wp_get_object_terms( $id, 'product_visibility', array( 'fields' => 'tt_ids' ) );
				if ( is_wp_error( $terms ) || array_intersect( $this->hidden_terms, $terms ) ) {
					continue;
				}
			}
			$posts[] = $post;
		}
		// Do not expose count/pagination hints from a broadened cache/filter result.
		if ( count( $posts ) !== count( $result['result'] ) ) {
			$result['next'] = $result['prev'] = false;
			$result['total_page'] = 0;
		}
		$result['result'] = $posts;
		return $result;
	}
}
