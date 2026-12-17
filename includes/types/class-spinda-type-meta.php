<?php
/**
 * Meta only: exports the chosen meta fields of existing posts and writes them
 * onto matching posts of another (or the same) post type. No posts are created
 * unless asked.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Type_Meta extends Spinda_Type_Post {

	public function id() {
		return 'meta';
	}

	public function label() {
		return __( 'Meta fields only', 'spinda-exportimport-data' );
	}

	public function subtypes() {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $slug => $type ) {
			if ( ! in_array( $slug, array( 'attachment', 'wp_block', 'wp_navigation', 'shop_order', 'shop_coupon', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' ), true ) ) {
				$out[ $slug ] = $type->labels->name . ' (' . $slug . ')';
			}
		}
		return $out;
	}

	/** Items are identified by title and slug only; everything else is meta. */
	public function core_columns() {
		return array();
	}

	public function taxonomies( $subtype ) {
		return array();
	}

	public function filters() {
		return array();
	}

	public function reserved_meta() {
		return array();
	}

	public function export_item( $id, array $columns ) {
		$post = get_post( $id );
		return array(
			'ID'         => $post->ID,
			'post_type'  => $post->post_type,
			'post_name'  => $post->post_name,
			'post_title' => $post->post_title,
		);
	}

	private function locate( array $row, array $ctx ) {
		$target = $ctx['target'];
		$match  = $ctx['match'];
		if ( 'id' === $match ) {
			return ! empty( $row['ID'] ) && get_post_type( (int) $row['ID'] ) === $target ? (int) $row['ID'] : 0;
		}
		if ( 'auto' === $match && ! empty( $row['ID'] ) ) {
			foreach ( self::find_by_mark( 'post', self::source_mark( $ctx, $row['ID'] ) ) as $id ) {
				if ( get_post_type( $id ) === $target ) {
					return $id;
				}
			}
		}
		$args = array(
			'post_type'      => $target,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'fields'         => 'ids',
			'posts_per_page' => 1,
		);
		if ( 'title' === $match && ! empty( $row['post_title'] ) ) {
			$args['title'] = $row['post_title'];
		} elseif ( 'title' !== $match && ! empty( $row['post_name'] ) ) {
			$args['name'] = $row['post_name'];
		} else {
			return 0;
		}
		$found = get_posts( $args );
		return $found ? (int) $found[0] : 0;
	}

	public function import_item( array $row, array &$ctx ) {
		$id      = $this->locate( $row, $ctx );
		$created = false;
		if ( ! $id ) {
			if ( 'create' !== $ctx['missing'] ) {
				return array( 'id' => 0, 'action' => 'skipped' );
			}
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'   => $ctx['target'],
						'post_title'  => '' !== (string) $row['post_title'] ? $row['post_title'] : __( '(no title)', 'spinda-exportimport-data' ),
						'post_name'   => isset( $row['post_name'] ) ? $row['post_name'] : '',
						'post_status' => 'draft',
					)
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Exception( $id->get_error_message() );
			}
			$created = true;
		}
		$ctx['kind'] = 'post';
		if ( ! empty( $row['ID'] ) ) {
			update_post_meta( $id, '_spinda_source', self::source_mark( $ctx, $row['ID'] ) );
		}
		$this->import_meta( $id, $row, $ctx );
		return array( 'id' => $id, 'action' => $created ? 'created' : 'updated' );
	}

	public function finalize_item( $id, array $row, array &$ctx ) {
		$ctx['kind'] = 'post';
		$this->import_meta( $id, $row, $ctx );
	}
}
