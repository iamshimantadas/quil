<?php
/**
 * Posts, pages and custom post types.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Type_Post extends Spinda_Type {

	/** Export term descriptions and term meta together with the terms of each item. */
	public $tax_details = true;

	private $term_cache = array();

	public function id() {
		return 'post';
	}

	public function label() {
		return __( 'Post types', 'spinda-exportimport-data' );
	}

	public function subtypes() {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $slug => $type ) {
			if ( ! in_array( $slug, array( 'attachment', 'product', 'product_variation', 'shop_order', 'shop_coupon', 'wp_block', 'wp_navigation', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' ), true ) ) {
				$out[ $slug ] = $type->labels->name . ' (' . $slug . ')';
			}
		}
		return $out;
	}

	public function core_columns() {
		return array(
			'post_title'     => 'Title',
			'post_name'      => 'Slug',
			'post_content'   => 'Content (HTML)',
			'post_excerpt'   => 'Excerpt',
			'post_status'    => 'Status',
			'post_date'      => 'Publish date',
			'post_modified'  => 'Modified date',
			'post_author'    => 'Author',
			'post_parent'    => 'Parent',
			'menu_order'     => 'Menu order',
			'comment_status' => 'Comment status',
			'ping_status'    => 'Ping status',
			'post_password'  => 'Post password',
			'page_template'  => 'Page template',
			'featured_image' => 'Featured image',
			'comments'       => 'Comments',
		);
	}

	public function taxonomies( $subtype ) {
		$out = array();
		foreach ( get_object_taxonomies( $subtype, 'objects' ) as $slug => $tax ) {
			$out[ $slug ] = $tax->labels->name;
		}
		return $out;
	}

	public function filters() {
		return array(
			array( 'status', 'Status', 'checks', array(
				'publish' => 'Published',
				'draft'   => 'Draft',
				'pending' => 'Pending',
				'private' => 'Private',
				'future'  => 'Scheduled',
			) ),
			array( 'date_from', 'Published from', 'date', array() ),
			array( 'date_to', 'Published to', 'date', array() ),
		);
	}

	public function reserved_meta() {
		return array( '_thumbnail_id', '_wp_page_template' );
	}

	protected function find_meta( $subtype ) {
		global $wpdb;
		return $this->scan_meta( $wpdb->postmeta, 'post_id', "INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id", "p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft')", array( $subtype ) );
	}

	public function query_ids( $subtype, array $filters ) {
		$args = array(
			'post_type'        => $subtype,
			'post_status'      => ! empty( $filters['status'] ) ? array_map( 'sanitize_key', (array) $filters['status'] ) : array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page'   => -1,
			'fields'           => 'ids',
			'orderby'          => array( 'parent' => 'ASC', 'ID' => 'ASC' ),
			'suppress_filters' => true,
		);
		if ( ! empty( $filters['ids'] ) ) {
			// Specific items: status and date filters do not apply.
			$args['post__in']    = array_map( 'intval', (array) $filters['ids'] );
			$args['post_status'] = array( 'publish', 'draft', 'pending', 'private', 'future' );
			return array_map( 'intval', get_posts( $args ) );
		}
		$date = array_filter(
			array(
				'after'  => isset( $filters['date_from'] ) ? sanitize_text_field( $filters['date_from'] ) : '',
				'before' => isset( $filters['date_to'] ) ? sanitize_text_field( $filters['date_to'] ) : '',
			)
		);
		if ( $date ) {
			$args['date_query'] = array( $date + array( 'inclusive' => true ) );
		}
		return array_map( 'intval', get_posts( $args ) );
	}

	public function search( $subtype, $q ) {
		$out = array();
		foreach ( get_posts(
			array(
				'post_type'        => $subtype,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				's'                => $q,
				'posts_per_page'   => 30,
				'orderby'          => '' === $q ? 'date' : 'relevance',
				'suppress_filters' => true,
			)
		) as $post ) {
			$title = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'spinda-exportimport-data' );
			$out[] = array( (int) $post->ID, $title . ' — #' . $post->ID . ' · ' . $post->post_status );
		}
		return $out;
	}

	public function export_item( $id, array $columns ) {
		$post = get_post( $id );
		$out  = array(
			'ID'        => $post->ID,
			'post_type' => $post->post_type,
		);
		foreach ( $columns as $column ) {
			if ( 0 === strpos( $column, 'tax:' ) ) {
				$out[ $column ] = $this->export_terms( $id, substr( $column, 4 ) );
				continue;
			}
			switch ( $column ) {
				case 'post_author':
					$user           = get_userdata( $post->post_author );
					$out[ $column ] = $user ? $user->user_email : '';
					break;
				case 'post_parent':
					$ref            = $post->post_parent ? Spinda_Meta::describe_post( $post->post_parent ) : null;
					$out[ $column ] = $ref ? Spinda_Meta::to_cell( $ref ) : '';
					break;
				case 'page_template':
					$out[ $column ] = (string) get_post_meta( $id, '_wp_page_template', true );
					break;
				case 'featured_image':
					$media          = Spinda_Media::describe( get_post_thumbnail_id( $id ) );
					$out[ $column ] = $media ? $media['url'] : '';
					break;
				case 'comments':
					$out[ $column ] = $this->export_comments( $id );
					break;
				default:
					if ( isset( $post->$column ) ) {
						$out[ $column ] = $post->$column;
					}
			}
		}
		return $out;
	}

	protected function export_terms( $id, $taxonomy ) {
		$terms = wp_get_object_terms( $id, $taxonomy );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return '';
		}
		$out = array();
		foreach ( $terms as $term ) {
			$path = array();
			foreach ( array_reverse( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) ) as $ancestor ) {
				$path[] = $this->term_node( get_term( $ancestor, $taxonomy ) );
			}
			$path[] = $this->term_node( $term );
			$out[]  = $path;
		}
		return Spinda_Meta::to_cell( $out );
	}

	/** One term with its description and every term meta value, so it can be rebuilt on another site. */
	protected function term_node( $term ) {
		if ( isset( $this->term_cache[ $term->term_id ] ) ) {
			return $this->term_cache[ $term->term_id ];
		}
		$node = array( 'name' => $term->name, 'slug' => $term->slug );
		if ( $this->tax_details ) {
			$node['description'] = (string) $term->description;
			$all                 = Spinda_Meta::all( 'term', $term->term_id );
			$meta                = array();
			foreach ( array_keys( $all ) as $key ) {
				if ( Spinda_Meta::is_blocked( 'term', $key ) || 0 === strpos( $key, 'product_count_' ) ) {
					continue;
				}
				$meta[ $key ] = Spinda_Meta::export_cell( $all, $key );
			}
			$node['meta'] = $meta;
		}
		$this->term_cache[ $term->term_id ] = $node;
		return $node;
	}

	/** Write description and meta of an exported term node onto a local term. */
	protected function apply_term_node( $term_id, $taxonomy, array $node, array &$ctx, $set_description ) {
		if ( $set_description && isset( $node['description'] ) && ( '' !== $node['description'] || ! empty( $ctx['clear_empty'] ) ) ) {
			wp_update_term( $term_id, $taxonomy, array( 'description' => wp_slash( $node['description'] ) ) );
		}
		foreach ( isset( $node['meta'] ) ? (array) $node['meta'] : array() as $key => $value ) {
			$ctx['source_key'] = $key;
			Spinda_Meta::import_cell( 'term', $term_id, (string) $key, $value, $ctx );
		}
		$ctx['kind'] = 'post';
	}

	/** Find or create the terms in a cell. Hand-written "Parent > Child | Other" also works. */
	protected function import_terms( $id, $taxonomy, $cell, array &$ctx ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			$ctx['errors'][] = "Taxonomy not registered here: {$taxonomy}";
			return;
		}
		if ( '' === $cell ) {
			if ( ! empty( $ctx['clear_empty'] ) ) {
				wp_set_object_terms( $id, array(), $taxonomy );
			}
			return;
		}
		$paths = Spinda_Meta::from_cell( $cell );
		if ( ! is_array( $paths ) ) {
			$paths = array();
			foreach ( array_filter( array_map( 'trim', explode( '|', $cell ) ) ) as $line ) {
				$paths[] = array_map(
					function ( $name ) {
						return array( 'name' => trim( $name ), 'slug' => sanitize_title( trim( $name ) ) );
					},
					explode( '>', $line )
				);
			}
		}
		$ids          = array();
		$hierarchical = is_taxonomy_hierarchical( $taxonomy );
		foreach ( $paths as $path ) {
			$parent = 0;
			$leaf   = 0;
			foreach ( $hierarchical ? $path : array( end( $path ) ) as $node ) {
				$term = get_term_by( 'slug', $node['slug'], $taxonomy );
				if ( $term ) {
					$leaf = (int) $term->term_id;
					if ( ! empty( $ctx['update_terms'] ) && ! isset( $ctx['done_terms'][ $taxonomy . ':' . $leaf ] ) ) {
						$ctx['done_terms'][ $taxonomy . ':' . $leaf ] = true;
						$this->apply_term_node( $leaf, $taxonomy, $node, $ctx, true );
					}
				} else {
					$args = array( 'slug' => $node['slug'], 'parent' => $parent );
					if ( ! empty( $node['description'] ) ) {
						$args['description'] = wp_slash( $node['description'] );
					}
					$new = wp_insert_term( wp_slash( $node['name'] ), $taxonomy, $args );
					if ( is_wp_error( $new ) ) {
						$ctx['errors'][] = "Term '{$node['name']}': " . $new->get_error_message();
						$leaf            = 0;
						break;
					}
					$leaf = (int) $new['term_id'];
					$ctx['done_terms'][ $taxonomy . ':' . $leaf ] = true;
					$this->apply_term_node( $leaf, $taxonomy, $node, $ctx, false );
				}
				$parent = $leaf;
			}
			if ( $leaf ) {
				$ids[] = $leaf;
			}
		}
		wp_set_object_terms( $id, $ids, $taxonomy );
	}

	protected function export_comments( $id ) {
		$out = array();
		foreach ( get_comments( array( 'post_id' => $id, 'status' => 'all', 'orderby' => 'comment_ID', 'order' => 'ASC' ) ) as $c ) {
			$out[] = array(
				'id'       => (int) $c->comment_ID,
				'parent'   => (int) $c->comment_parent,
				'author'   => $c->comment_author,
				'email'    => $c->comment_author_email,
				'url'      => $c->comment_author_url,
				'content'  => $c->comment_content,
				'date'     => $c->comment_date,
				'approved' => $c->comment_approved,
				'type'     => $c->comment_type,
				'rating'   => get_comment_meta( $c->comment_ID, 'rating', true ),
			);
		}
		return $out ? Spinda_Meta::to_cell( $out ) : '';
	}

	protected function import_comments( $id, $cell, array &$ctx ) {
		$comments = Spinda_Meta::from_cell( $cell );
		if ( ! is_array( $comments ) ) {
			return;
		}
		$existing = array();
		foreach ( get_comments( array( 'post_id' => $id, 'status' => 'all' ) ) as $c ) {
			$existing[ md5( $c->comment_author_email . $c->comment_date . $c->comment_content ) ] = (int) $c->comment_ID;
		}
		$ids = array();
		foreach ( $comments as $c ) {
			$hash = md5( $c['email'] . $c['date'] . $c['content'] );
			if ( isset( $existing[ $hash ] ) ) {
				$ids[ $c['id'] ] = $existing[ $hash ];
				continue;
			}
			$new = wp_insert_comment(
				wp_slash(
					array(
						'comment_post_ID'      => $id,
						'comment_parent'       => isset( $ids[ $c['parent'] ] ) ? $ids[ $c['parent'] ] : 0,
						'comment_author'       => sanitize_text_field( $c['author'] ),
						'comment_author_email' => sanitize_email( $c['email'] ),
						'comment_author_url'   => esc_url_raw( $c['url'] ),
						'comment_content'      => wp_kses_post( $c['content'] ),
						'comment_date'         => sanitize_text_field( $c['date'] ),
						'comment_approved'     => sanitize_text_field( $c['approved'] ),
						'comment_type'         => sanitize_key( $c['type'] ),
					)
				)
			);
			if ( $new ) {
				$ids[ $c['id'] ] = $new;
				if ( ! empty( $c['rating'] ) ) {
					update_comment_meta( $new, 'rating', (int) $c['rating'] );
				}
			}
		}
	}

	/** Existing item in the target type that this row should update. */
	protected function find_existing( array $row, array $ctx ) {
		$match = $ctx['match'];
		if ( 'none' === $match ) {
			return 0;
		}
		$target = $ctx['target'];
		if ( 'auto' === $match && ! empty( $row['ID'] ) ) {
			foreach ( self::find_by_mark( 'post', self::source_mark( $ctx, $row['ID'] ) ) as $id ) {
				if ( get_post_type( $id ) === $target && 'trash' !== get_post_status( $id ) ) {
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

	/** Post fields from the row, ready for wp_insert_post(). */
	protected function post_data( array $row, array &$ctx ) {
		$data = array();
		foreach ( array( 'post_title', 'post_name', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_modified', 'menu_order', 'comment_status', 'ping_status', 'post_password' ) as $field ) {
			if ( isset( $row[ $field ] ) && ( '' !== $row[ $field ] || ! empty( $ctx['clear_empty'] ) ) ) {
				$data[ $field ] = $row[ $field ];
			}
		}
		unset( $data['post_modified'] ); // WordPress sets it; written afterwards.
		if ( ! empty( $ctx['status'] ) ) {
			$data['post_status'] = $ctx['status'];
		}
		if ( ! empty( $row['post_author'] ) ) {
			$user = get_user_by( 'email', $row['post_author'] );
			$user = $user ? $user : get_user_by( 'login', $row['post_author'] );
			if ( $user ) {
				$data['post_author'] = $user->ID;
			}
		}
		return $data;
	}

	public function import_item( array $row, array &$ctx ) {
		$existing = $this->find_existing( $row, $ctx );
		if ( $existing && 'skip' === $ctx['existing'] ) {
			return array( 'id' => $existing, 'action' => 'skipped' );
		}
		$data              = $this->post_data( $row, $ctx );
		$data['post_type'] = $ctx['target'];
		if ( $existing ) {
			$data['ID']        = $existing;
			$data['edit_date'] = isset( $data['post_date'] );
			$id         = wp_update_post( wp_slash( $data ), true );
		} else {
			$data += array( 'post_title' => '', 'post_status' => 'draft', 'post_content' => '' );
			// wp_insert_post() refuses a post with no title, content and excerpt.
			if ( '' === $data['post_title'] . $data['post_content'] ) {
				$data['post_title'] = __( '(no title)', 'spinda-exportimport-data' );
			}
			$id = wp_insert_post( wp_slash( $data ), true );
		}
		if ( is_wp_error( $id ) ) {
			throw new Exception( $id->get_error_message() );
		}
		$this->after_save( $id, $row, $ctx );
		return array( 'id' => $id, 'action' => $existing ? 'updated' : 'created' );
	}

	/** Everything that needs the post ID. */
	protected function after_save( $id, array $row, array &$ctx ) {
		global $wpdb;
		$ctx['kind'] = 'post';
		if ( ! empty( $row['ID'] ) ) {
			update_post_meta( $id, '_spinda_source', self::source_mark( $ctx, $row['ID'] ) );
		}
		if ( ! empty( $row['post_content'] ) ) {
			$content = Spinda_Media::localize_html( $row['post_content'], $id, $ctx );
			if ( $content !== $row['post_content'] ) {
				wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content ) ) );
			}
		}
		if ( ! empty( $row['page_template'] ) ) {
			update_post_meta( $id, '_wp_page_template', sanitize_text_field( $row['page_template'] ) );
		}
		if ( ! empty( $row['featured_image'] ) ) {
			$image = Spinda_Media::import( $row['featured_image'], $id, $ctx );
			if ( $image ) {
				set_post_thumbnail( $id, $image );
			}
		}
		foreach ( $row as $column => $cell ) {
			if ( 0 === strpos( $column, 'tax:' ) ) {
				$target = isset( $ctx['map'][ $column ] ) && '' !== $ctx['map'][ $column ] ? $ctx['map'][ $column ] : substr( $column, 4 );
				$this->import_terms( $id, $target, $cell, $ctx );
			}
		}
		$this->import_meta( $id, $row, $ctx );
		if ( ! empty( $row['comments'] ) ) {
			$this->import_comments( $id, $row['comments'], $ctx );
		}
		$this->set_parent( $id, $row, $ctx );
		if ( ! empty( $row['post_modified'] ) ) {
			$wpdb->update( $wpdb->posts, array( 'post_modified' => $row['post_modified'], 'post_modified_gmt' => get_gmt_from_date( $row['post_modified'] ) ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
	}

	protected function set_parent( $id, array $row, array &$ctx ) {
		if ( empty( $row['post_parent'] ) ) {
			return;
		}
		$ref = Spinda_Meta::from_cell( $row['post_parent'] );
		if ( ! is_array( $ref ) ) {
			$ref = array( 'slug' => $ref, 'type' => $ctx['target'] );
		} elseif ( isset( $ref['type'], $ctx['source_subtype'] ) && $ref['type'] === $ctx['source_subtype'] ) {
			$ref['type'] = $ctx['target'];
		}
		$parent = self::find_post( $ref, $ctx );
		if ( $parent && $parent !== $id ) {
			wp_update_post( array( 'ID' => $id, 'post_parent' => $parent ) );
		} else {
			$ctx['unresolved'] = true;
		}
	}

	public function finalize_item( $id, array $row, array &$ctx ) {
		$ctx['kind'] = 'post';
		$this->set_parent( $id, $row, $ctx );
		$this->import_meta( $id, $row, $ctx );
	}
}
