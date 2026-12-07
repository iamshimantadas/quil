<?php
/**
 * Taxonomy terms and term meta.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Type_Term extends Spinda_Type {

	public $kind = 'term';

	public function id() {
		return 'term';
	}

	public function label() {
		return __( 'Taxonomies', 'spinda-exportimport-data' );
	}

	public function subtypes() {
		$out = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $slug => $tax ) {
			$out[ $slug ] = $tax->labels->name . ' (' . $slug . ')';
		}
		return $out;
	}

	public function core_columns() {
		return array(
			'name'        => 'Name',
			'slug'        => 'Slug',
			'description' => 'Description',
			'parent'      => 'Parent',
			'image'       => 'Thumbnail image',
		);
	}

	public function reserved_meta() {
		return array( 'thumbnail_id', 'product_count_product_cat', 'product_count_product_tag' );
	}

	protected function find_meta( $subtype ) {
		global $wpdb;
		return $this->scan_meta( $wpdb->termmeta, 'term_id', "INNER JOIN {$wpdb->term_taxonomy} t ON t.term_id = m.term_id", 't.taxonomy = %s', array( $subtype ) );
	}

	/** Parents come before their children. */
	public function query_ids( $subtype, array $filters ) {
		$terms = get_terms( array( 'taxonomy' => $subtype, 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$depth = array();
		foreach ( $terms as $term ) {
			$depth[ $term->term_id ] = count( get_ancestors( $term->term_id, $subtype, 'taxonomy' ) );
		}
		asort( $depth );
		return array_map( 'intval', array_keys( $depth ) );
	}

	public function export_item( $id, array $columns ) {
		$term = get_term( $id );
		$out  = array( 'ID' => $id, 'taxonomy' => $term->taxonomy );
		foreach ( $columns as $column ) {
			if ( 'parent' === $column ) {
				$parent         = $term->parent ? get_term( $term->parent, $term->taxonomy ) : null;
				$out[ $column ] = $parent ? $parent->slug : '';
			} elseif ( 'image' === $column ) {
				$media          = Spinda_Media::describe( get_term_meta( $id, 'thumbnail_id', true ) );
				$out[ $column ] = $media ? $media['url'] : '';
			} else {
				$out[ $column ] = (string) $term->$column;
			}
		}
		return $out;
	}

	public function import_item( array $row, array &$ctx ) {
		$taxonomy = $ctx['target'];
		$name     = isset( $row['name'] ) ? $row['name'] : '';
		$slug     = ! empty( $row['slug'] ) ? $row['slug'] : sanitize_title( $name );

		$term = 'none' !== $ctx['match'] && $slug ? get_term_by( 'slug', $slug, $taxonomy ) : false;
		if ( $term && 'skip' === $ctx['existing'] ) {
			return array( 'id' => (int) $term->term_id, 'action' => 'skipped' );
		}

		$args = array();
		if ( ! empty( $row['slug'] ) ) {
			$args['slug'] = $slug;
		}
		if ( isset( $row['description'] ) && ( '' !== $row['description'] || ! empty( $ctx['clear_empty'] ) ) ) {
			$args['description'] = wp_slash( $row['description'] );
		}
		if ( $term ) {
			if ( '' !== $name ) {
				$args['name'] = wp_slash( $name );
			}
			$result = wp_update_term( $term->term_id, $taxonomy, $args );
		} else {
			if ( '' === $name ) {
				throw new Exception( 'Row has no term name.' );
			}
			if ( 'none' === $ctx['match'] ) {
				unset( $args['slug'] ); // Let WordPress make a unique one.
			}
			$result = wp_insert_term( wp_slash( $name ), $taxonomy, $args );
		}
		if ( is_wp_error( $result ) ) {
			throw new Exception( $result->get_error_message() );
		}
		$id = (int) $result['term_id'];

		if ( ! empty( $row['ID'] ) ) {
			update_term_meta( $id, '_spinda_source', self::source_mark( $ctx, $row['ID'] ) );
		}
		$this->set_parent( $id, $row, $ctx );
		if ( ! empty( $row['image'] ) ) {
			$image = Spinda_Media::import( $row['image'], 0, $ctx );
			if ( $image ) {
				update_term_meta( $id, 'thumbnail_id', $image );
			}
		}
		$this->import_meta( $id, $row, $ctx );
		return array( 'id' => $id, 'action' => $term ? 'updated' : 'created' );
	}

	private function set_parent( $id, array $row, array &$ctx ) {
		if ( empty( $row['parent'] ) || ! is_taxonomy_hierarchical( $ctx['target'] ) ) {
			return;
		}
		$parent = get_term_by( 'slug', $row['parent'], $ctx['target'] );
		if ( $parent && (int) $parent->term_id !== $id ) {
			wp_update_term( $id, $ctx['target'], array( 'parent' => (int) $parent->term_id ) );
		} else {
			$ctx['unresolved'] = true;
		}
	}

	public function finalize_item( $id, array $row, array &$ctx ) {
		$this->set_parent( $id, $row, $ctx );
		$this->import_meta( $id, $row, $ctx );
	}
}
