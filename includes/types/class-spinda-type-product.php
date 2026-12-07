<?php
/**
 * WooCommerce products and variations, saved through the WooCommerce CRUD API.
 *
 * Variations are separate rows (product_type = variation) placed after their parent.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Type_Product extends Spinda_Type_Post {

	/** Column => WC_Product property, for values that map one to one. */
	const PROPS = array(
		'sku'                => 'sku',
		'regular_price'      => 'regular_price',
		'sale_price'         => 'sale_price',
		'sale_from'          => 'date_on_sale_from',
		'sale_to'            => 'date_on_sale_to',
		'tax_status'         => 'tax_status',
		'tax_class'          => 'tax_class',
		'manage_stock'       => 'manage_stock',
		'stock_quantity'     => 'stock_quantity',
		'stock_status'       => 'stock_status',
		'backorders'         => 'backorders',
		'low_stock_amount'   => 'low_stock_amount',
		'sold_individually'  => 'sold_individually',
		'weight'             => 'weight',
		'length'             => 'length',
		'width'              => 'width',
		'height'             => 'height',
		'virtual'            => 'virtual',
		'downloadable'       => 'downloadable',
		'download_limit'     => 'download_limit',
		'download_expiry'    => 'download_expiry',
		'featured'           => 'featured',
		'catalog_visibility' => 'catalog_visibility',
		'purchase_note'      => 'purchase_note',
		'reviews_allowed'    => 'reviews_allowed',
		'product_url'        => 'product_url',
		'button_text'        => 'button_text',
	);

	const BOOLS = array( 'manage_stock', 'sold_individually', 'virtual', 'downloadable', 'featured', 'reviews_allowed' );

	const LINKS = array(
		'upsells'          => 'upsell_ids',
		'cross_sells'      => 'cross_sell_ids',
		'grouped_products' => 'children',
	);

	public function id() {
		return 'product';
	}

	public function label() {
		return __( 'WooCommerce products', 'spinda-exportimport-data' );
	}

	public function available() {
		return class_exists( 'WooCommerce' );
	}

	public function subtypes() {
		return array( 'product' => 'Products' );
	}

	public function core_columns() {
		$core = parent::core_columns();
		unset( $core['page_template'], $core['comment_status'], $core['ping_status'] );
		$core['comments'] = 'Reviews';
		foreach ( array_keys( self::PROPS ) as $column ) {
			$core[ $column ] = ucfirst( str_replace( '_', ' ', $column ) );
		}
		return $core + array(
			'product_type'       => 'Product type',
			'shipping_class'     => 'Shipping class',
			'gallery'            => 'Gallery images',
			'attributes'         => 'Attributes',
			'default_attributes' => 'Default attributes',
			'downloads'          => 'Downloadable files',
			'upsells'            => 'Up-sells',
			'cross_sells'        => 'Cross-sells',
			'grouped_products'   => 'Grouped products',
		);
	}

	public function taxonomies( $subtype ) {
		$out = parent::taxonomies( 'product' );
		foreach ( array_keys( $out ) as $slug ) {
			if ( 0 === strpos( $slug, 'pa_' ) || in_array( $slug, array( 'product_type', 'product_visibility', 'product_shipping_class' ), true ) ) {
				unset( $out[ $slug ] );
			}
		}
		return $out;
	}

	public function reserved_meta() {
		return array( '_thumbnail_id', '_sku', '_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to', '_tax_status', '_tax_class', '_manage_stock', '_stock', '_stock_status', '_backorders', '_low_stock_amount', '_sold_individually', '_weight', '_length', '_width', '_height', '_virtual', '_downloadable', '_download_limit', '_download_expiry', '_downloadable_files', '_purchase_note', '_product_image_gallery', '_product_attributes', '_default_attributes', '_upsell_ids', '_crosssell_ids', '_children', '_product_url', '_button_text', '_product_version', 'total_sales', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', '_featured', '_visibility', '_variation_description', '_global_unique_id' );
	}

	public function query_ids( $subtype, array $filters ) {
		$out = array();
		foreach ( parent::query_ids( 'product', $filters ) as $id ) {
			$out[]   = $id;
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variable' ) ) {
				$out = array_merge( $out, array_map( 'intval', $product->get_children() ) );
			}
		}
		return $out;
	}

	protected function find_meta( $subtype ) {
		global $wpdb;
		return $this->scan_meta( $wpdb->postmeta, 'post_id', "INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id", "p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_key NOT LIKE %s", array( 'attribute\_%' ) );
	}

	public function export_item( $id, array $columns ) {
		$product   = wc_get_product( $id );
		$variation = $product->is_type( 'variation' );
		$own       = array_merge( array_keys( self::PROPS ), array_keys( self::LINKS ), array( 'product_type', 'shipping_class', 'gallery', 'attributes', 'default_attributes', 'downloads' ) );
		$out       = parent::export_item( $id, array_diff( $columns, $own ) );

		// Structural columns a variation cannot be rebuilt without.
		$out['product_type']   = $product->get_type();
		$out['product_parent'] = $variation ? Spinda_Meta::to_cell( Spinda_Meta::describe_post( $product->get_parent_id() ) ) : '';
		if ( $variation ) {
			$out['variation_attributes'] = Spinda_Meta::to_cell( $product->get_attributes( 'edit' ) );
		}

		foreach ( array_intersect( $columns, $own ) as $column ) {
			if ( isset( self::PROPS[ $column ] ) ) {
				$getter = 'get_' . self::PROPS[ $column ];
				if ( ! is_callable( array( $product, $getter ) ) ) {
					continue;
				}
				$value = $product->$getter( 'edit' );
				if ( $value instanceof DateTimeInterface ) {
					$value = $value->format( 'c' );
				} elseif ( is_bool( $value ) ) {
					$value = $value ? 'yes' : 'no';
				}
				$out[ $column ] = (string) $value;
			} elseif ( isset( self::LINKS[ $column ] ) ) {
				$getter = 'get_' . self::LINKS[ $column ];
				$refs   = is_callable( array( $product, $getter ) ) && ( 'grouped_products' !== $column || $product->is_type( 'grouped' ) )
					? array_values( array_filter( array_map( array( 'Spinda_Meta', 'describe_post' ), $product->$getter( 'edit' ) ) ) ) : array();
				$out[ $column ] = $refs ? Spinda_Meta::to_cell( $refs ) : '';
			} elseif ( 'shipping_class' === $column ) {
				$out[ $column ] = $product->get_shipping_class();
			} elseif ( 'gallery' === $column ) {
				$urls           = array_filter( array_map( 'wp_get_attachment_url', $product->get_gallery_image_ids( 'edit' ) ) );
				$out[ $column ] = implode( '|', $urls );
			} elseif ( 'attributes' === $column && ! $variation ) {
				$list = array();
				foreach ( $product->get_attributes( 'edit' ) as $attribute ) {
					$taxonomy = $attribute->is_taxonomy();
					$list[]   = array(
						'name'      => $attribute->get_name(),
						'label'     => $taxonomy ? wc_attribute_label( $attribute->get_name() ) : $attribute->get_name(),
						'taxonomy'  => $taxonomy,
						'values'    => $taxonomy ? wp_list_pluck( $attribute->get_terms(), 'name', 'slug' ) : $attribute->get_options(),
						'visible'   => $attribute->get_visible(),
						'variation' => $attribute->get_variation(),
						'position'  => $attribute->get_position(),
					);
				}
				$out[ $column ] = $list ? Spinda_Meta::to_cell( $list ) : '';
			} elseif ( 'default_attributes' === $column && ! $variation ) {
				$defaults       = $product->get_default_attributes( 'edit' );
				$out[ $column ] = $defaults ? Spinda_Meta::to_cell( $defaults ) : '';
			} elseif ( 'downloads' === $column ) {
				$files = array();
				foreach ( $product->get_downloads( 'edit' ) as $file ) {
					$files[] = array( 'name' => $file->get_name(), 'url' => $file->get_file() );
				}
				$out[ $column ] = $files ? Spinda_Meta::to_cell( $files ) : '';
			}
		}
		return $out;
	}

	public function import_item( array $row, array &$ctx ) {
		$type      = ! empty( $row['product_type'] ) ? sanitize_key( $row['product_type'] ) : '';
		$variation = 'variation' === $type;
		$parent_id = 0;

		$ctx['target'] = $variation ? 'product_variation' : 'product';
		$existing      = 0;
		if ( 'none' !== $ctx['match'] && ! empty( $row['sku'] ) ) {
			$existing = (int) wc_get_product_id_by_sku( $row['sku'] );
		}
		$existing = $existing ? $existing : $this->find_existing( $row, $ctx );
		if ( $existing && 'skip' === $ctx['existing'] ) {
			return array( 'id' => $existing, 'action' => 'skipped' );
		}

		if ( $variation ) {
			$ref       = Spinda_Meta::from_cell( isset( $row['product_parent'] ) ? $row['product_parent'] : '' );
			$parent_id = is_array( $ref ) ? self::find_post( $ref, $ctx ) : 0;
			if ( ! $parent_id && ! $existing ) {
				throw new Exception( 'Parent product of this variation was not found.' );
			}
		}

		$current = $existing ? wc_get_product( $existing ) : null;
		$type    = $type ? $type : ( $current ? $current->get_type() : 'simple' );
		$class   = WC_Product_Factory::get_classname_from_product_type( $type );
		if ( ! $class || ! class_exists( $class ) ) {
			throw new Exception( "Product type '{$type}' is not available on this site." );
		}
		$product = new $class( $existing );

		$data = $this->post_data( $row, $ctx );
		$sets = array(
			'post_title'   => 'name',
			'post_name'    => 'slug',
			'post_content' => 'description',
			'post_excerpt' => 'short_description',
			'post_status'  => 'status',
			'post_date'    => 'date_created',
			'menu_order'   => 'menu_order',
		);
		if ( $variation ) {
			$sets['post_content'] = 'description';
			unset( $sets['post_excerpt'] );
			if ( $parent_id ) {
				$product->set_parent_id( $parent_id );
			}
		}
		foreach ( $sets as $column => $prop ) {
			if ( isset( $data[ $column ] ) ) {
				$this->set_prop( $product, $prop, $data[ $column ], $ctx );
			}
		}
		foreach ( self::PROPS as $column => $prop ) {
			if ( ! isset( $row[ $column ] ) || ( '' === $row[ $column ] && empty( $ctx['clear_empty'] ) ) ) {
				continue;
			}
			$value = in_array( $column, self::BOOLS, true ) ? self::yes( $row[ $column ] ) : $row[ $column ];
			$this->set_prop( $product, $prop, $value, $ctx );
		}
		if ( ! empty( $row['shipping_class'] ) ) {
			$term = get_term_by( 'slug', $row['shipping_class'], 'product_shipping_class' );
			if ( ! $term ) {
				$new = wp_insert_term( $row['shipping_class'], 'product_shipping_class' );
			}
			$class_id = $term ? $term->term_id : ( is_wp_error( $new ) ? 0 : $new['term_id'] );
			$product->set_shipping_class_id( $class_id );
		}
		if ( ! empty( $row['attributes'] ) && ! $variation ) {
			$product->set_attributes( $this->build_attributes( Spinda_Meta::from_cell( $row['attributes'] ) ) );
		}
		if ( ! empty( $row['variation_attributes'] ) && $variation ) {
			$product->set_attributes( (array) Spinda_Meta::from_cell( $row['variation_attributes'] ) );
		}
		if ( ! empty( $row['default_attributes'] ) && ! $variation ) {
			$product->set_default_attributes( (array) Spinda_Meta::from_cell( $row['default_attributes'] ) );
		}

		$id = $product->save();
		if ( ! $id ) {
			throw new Exception( 'WooCommerce could not save the product.' );
		}

		if ( ! empty( $row['gallery'] ) ) {
			$images = array();
			foreach ( array_filter( explode( '|', $row['gallery'] ) ) as $url ) {
				$images[] = Spinda_Media::import( $url, $id, $ctx );
			}
			$product->set_gallery_image_ids( array_filter( $images ) );
		}
		if ( ! empty( $row['downloads'] ) ) {
			$files = array();
			foreach ( (array) Spinda_Meta::from_cell( $row['downloads'] ) as $file ) {
				$media = Spinda_Media::import( $file['url'], $id, $ctx );
				$url   = $media ? wp_get_attachment_url( $media ) : esc_url_raw( $file['url'] );
				$item  = new WC_Product_Download();
				$item->set_id( md5( $url ) );
				$item->set_name( sanitize_text_field( $file['name'] ) );
				$item->set_file( $url );
				$files[] = $item;
			}
			try {
				$product->set_downloads( $files );
			} catch ( Exception $e ) {
				$ctx['errors'][] = 'Downloads: ' . $e->getMessage();
			}
		}
		$product->save();

		// Title, content and props are already saved; only the shared post extras remain.
		$extras = $row;
		unset( $extras['post_parent'] );
		$this->after_save( $id, $extras, $ctx );
		$this->set_links( $id, $row, $ctx );
		return array( 'id' => $id, 'action' => $existing ? 'updated' : 'created' );
	}

	private function set_prop( $product, $prop, $value, array &$ctx ) {
		$setter = 'set_' . $prop;
		if ( ! is_callable( array( $product, $setter ) ) ) {
			return;
		}
		try {
			$product->$setter( $value );
		} catch ( Exception $e ) {
			$ctx['errors'][] = "{$prop}: " . $e->getMessage();
		}
	}

	private function build_attributes( $list ) {
		$out = array();
		foreach ( (array) $list as $data ) {
			$attribute = new WC_Product_Attribute();
			$name      = $data['name'];
			$options   = array_values( (array) $data['values'] );
			if ( ! empty( $data['taxonomy'] ) ) {
				$slug = preg_replace( '/^pa_/', '', $name );
				$id   = wc_attribute_taxonomy_id_by_name( $slug );
				if ( ! $id ) {
					$id = wc_create_attribute( array( 'name' => $data['label'], 'slug' => $slug ) );
					if ( is_wp_error( $id ) ) {
						continue;
					}
				}
				if ( ! taxonomy_exists( $name ) ) {
					register_taxonomy( $name, array( 'product' ) );
				}
				$options = array();
				foreach ( (array) $data['values'] as $slug => $label ) {
					$term = get_term_by( 'slug', (string) $slug, $name );
					if ( $term ) {
						$options[] = (int) $term->term_id;
						continue;
					}
					$new = wp_insert_term( $label, $name, array( 'slug' => (string) $slug ) );
					if ( ! is_wp_error( $new ) ) {
						$options[] = (int) $new['term_id'];
					}
				}
				$attribute->set_id( $id );
			}
			$attribute->set_name( $name );
			$attribute->set_options( $options );
			$attribute->set_position( (int) $data['position'] );
			$attribute->set_visible( ! empty( $data['visible'] ) );
			$attribute->set_variation( ! empty( $data['variation'] ) );
			$out[] = $attribute;
		}
		return $out;
	}

	/** Up-sells, cross-sells and grouped children; targets may be imported later. */
	private function set_links( $id, array $row, array &$ctx ) {
		$product = wc_get_product( $id );
		$changed = false;
		foreach ( self::LINKS as $column => $prop ) {
			if ( empty( $row[ $column ] ) || ! is_callable( array( $product, 'set_' . $prop ) ) ) {
				continue;
			}
			$ids = array();
			foreach ( (array) Spinda_Meta::from_cell( $row[ $column ] ) as $ref ) {
				$found = self::find_post( $ref, $ctx );
				if ( $found ) {
					$ids[] = $found;
				} else {
					$ctx['unresolved'] = true;
				}
			}
			$product->{'set_' . $prop}( $ids );
			$changed = true;
		}
		if ( $changed ) {
			$product->save();
		}
	}

	public function finalize_item( $id, array $row, array &$ctx ) {
		$ctx['kind'] = 'post';
		$this->set_links( $id, $row, $ctx );
		$this->import_meta( $id, $row, $ctx );
	}
}
