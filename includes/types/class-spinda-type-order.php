<?php
/**
 * WooCommerce orders, read and written through the WooCommerce CRUD classes so
 * both classic (posts) and High-Performance Order Storage sites work.
 *
 * An order is exported as one JSON item: core fields, addresses, totals, line /
 * shipping / fee / tax / coupon lines (with their item meta), refunds, notes and
 * any order meta the admin ticked. Customers travel as account details, and are
 * found again by email on import.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Type_Order extends Spinda_Type {

	public $kind = 'order';

	const ITEM_TYPES = array(
		'line_items'     => 'line_item',
		'shipping_lines' => 'shipping',
		'fee_lines'      => 'fee',
		'tax_lines'      => 'tax',
		'coupon_lines'   => 'coupon',
	);

	/** Order data covered by the standard fields, so it is not offered as meta. */
	const CORE_META = '/^_(billing_|shipping_)|^_(order_total|order_tax|order_shipping|order_shipping_tax|cart_discount|cart_discount_tax|order_currency|prices_include_tax|customer_user|payment_method|payment_method_title|transaction_id|customer_ip_address|customer_user_agent|created_via|customer_note|date_paid|date_completed|paid_date|completed_date|order_version|order_key|cart_hash)$/';

	public function id() {
		return 'order';
	}

	public function label() {
		return __( 'WooCommerce orders', 'spinda-exportimport-data' );
	}

	public function available() {
		return class_exists( 'WooCommerce' );
	}

	public function subtypes() {
		return array( 'shop_order' => __( 'Orders', 'spinda-exportimport-data' ) );
	}

	public function core_columns() {
		return array(
			'status'         => 'Status',
			'dates'          => 'Dates (created, paid, completed)',
			'billing'        => 'Billing address',
			'shipping'       => 'Shipping address',
			'payment'        => 'Payment method and transaction ID',
			'totals'         => 'Currency, totals and tax summary',
			'customer_note'  => 'Customer note',
			'technical'      => 'Order key, created via, IP address, user agent',
			'line_items'     => 'Products (line items)',
			'shipping_lines' => 'Shipping lines',
			'fee_lines'      => 'Fees',
			'tax_lines'      => 'Tax lines',
			'coupon_lines'   => 'Coupons used',
			'refunds'        => 'Refunds',
			'notes'          => 'Order notes',
		);
	}

	public function filters() {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$statuses[ preg_replace( '/^wc-/', '', $key ) ] = $label;
		}
		return array(
			array( 'status', 'Order status', 'checks', $statuses ),
			array( 'date_from', 'Placed from', 'date', array() ),
			array( 'date_to', 'Placed to', 'date', array() ),
		);
	}

	private function hpos() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	protected function find_meta( $subtype ) {
		global $wpdb;
		if ( $this->hpos() ) {
			$found = $this->scan_meta( $wpdb->prefix . 'wc_orders_meta', 'order_id', "INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = m.order_id", "o.type = 'shop_order'", array() );
		} else {
			$found = $this->scan_meta( $wpdb->postmeta, 'post_id', "INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id", "p.post_type = 'shop_order'", array() );
		}
		foreach ( array_keys( $found ) as $key ) {
			if ( preg_match( self::CORE_META, $key ) ) {
				unset( $found[ $key ] );
			}
		}
		return $found;
	}

	/* ---------- Query ---------- */

	public function query_ids( $subtype, array $filters ) {
		if ( ! empty( $filters['ids'] ) ) {
			$out = array();
			foreach ( (array) $filters['ids'] as $id ) {
				$order = wc_get_order( (int) $id );
				if ( $order && 'shop_order' === $order->get_type() ) {
					$out[] = (int) $id;
				}
			}
			return $out;
		}
		$all      = array_map(
			function ( $key ) {
				return preg_replace( '/^wc-/', '', $key );
			},
			array_keys( wc_get_order_statuses() )
		);
		$statuses = ! empty( $filters['status'] ) ? array_values( array_intersect( $all, array_map( 'sanitize_key', (array) $filters['status'] ) ) ) : $all;
		$args     = array(
			'type'    => 'shop_order',
			'limit'   => -1,
			'return'  => 'ids',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'status'  => $statuses,
		);
		$from     = ! empty( $filters['date_from'] ) ? strtotime( sanitize_text_field( $filters['date_from'] ) . ' 00:00:00' ) : 0;
		$to       = ! empty( $filters['date_to'] ) ? strtotime( sanitize_text_field( $filters['date_to'] ) . ' 23:59:59' ) : 0;
		if ( $from && $to ) {
			$args['date_created'] = $from . '...' . $to;
		} elseif ( $from ) {
			$args['date_created'] = '>=' . $from;
		} elseif ( $to ) {
			$args['date_created'] = '<=' . $to;
		}
		return array_map( 'intval', wc_get_orders( $args ) );
	}

	public function search( $subtype, $q ) {
		$ids = array();
		if ( ctype_digit( $q ) ) {
			$ids[] = (int) $q;
		}
		if ( '' !== $q && function_exists( 'wc_order_search' ) ) {
			$ids = array_merge( $ids, (array) wc_order_search( $q ) );
		} elseif ( '' === $q ) {
			$ids = wc_get_orders( array( 'type' => 'shop_order', 'limit' => 30, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'DESC' ) );
		}
		$out = array();
		foreach ( array_slice( array_unique( array_map( 'intval', $ids ) ), 0, 30 ) as $id ) {
			$order = wc_get_order( $id );
			if ( $order && 'shop_order' === $order->get_type() ) {
				$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
				$out[] = array( $id, '#' . $order->get_order_number() . ' — ' . ( $name ? $name : $order->get_billing_email() ) . ' — ' . wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) . ' · ' . $order->get_status() );
			}
		}
		return $out;
	}

	/* ---------- Export ---------- */

	private static function date( $date ) {
		return $date ? $date->format( 'c' ) : '';
	}

	private function product_ref( $id ) {
		$product = $id ? wc_get_product( $id ) : false;
		if ( ! $product ) {
			return array( 'id' => (int) $id );
		}
		return array(
			'id'   => (int) $id,
			'sku'  => $product->get_sku(),
			'slug' => $product->get_slug(),
			'name' => $product->get_name(),
		);
	}

	private function item_meta( $item ) {
		$out = array();
		foreach ( $item->get_meta_data() as $meta ) {
			$data  = $meta->get_data();
			$out[] = array( 'key' => $data['key'], 'value' => $data['value'] );
		}
		return $out;
	}

	private function item_data( $item, $type ) {
		$d = array(
			'id'   => $item->get_id(),
			'name' => $item->get_name(),
		);
		switch ( $type ) {
			case 'line_item':
				$d += array(
					'product'      => $this->product_ref( $item->get_product_id() ),
					'variation'    => $item->get_variation_id() ? $this->product_ref( $item->get_variation_id() ) : '',
					'quantity'     => $item->get_quantity(),
					'tax_class'    => $item->get_tax_class(),
					'subtotal'     => $item->get_subtotal(),
					'subtotal_tax' => $item->get_subtotal_tax(),
					'total'        => $item->get_total(),
					'total_tax'    => $item->get_total_tax(),
					'taxes'        => $item->get_taxes(),
				);
				break;
			case 'shipping':
				$d += array(
					'method_title' => $item->get_method_title(),
					'method_id'    => $item->get_method_id(),
					'instance_id'  => $item->get_instance_id(),
					'total'        => $item->get_total(),
					'total_tax'    => $item->get_total_tax(),
					'taxes'        => $item->get_taxes(),
				);
				break;
			case 'fee':
				$d += array(
					'tax_class'  => $item->get_tax_class(),
					'tax_status' => $item->get_tax_status(),
					'total'      => $item->get_total(),
					'total_tax'  => $item->get_total_tax(),
					'taxes'      => $item->get_taxes(),
				);
				break;
			case 'tax':
				$d += array(
					'rate_code'          => $item->get_rate_code(),
					'rate_id'            => $item->get_rate_id(),
					'label'              => $item->get_label(),
					'compound'           => $item->get_compound(),
					'tax_total'          => $item->get_tax_total(),
					'shipping_tax_total' => $item->get_shipping_tax_total(),
					'rate_percent'       => $item->get_rate_percent(),
				);
				break;
			case 'coupon':
				$d += array(
					'code'         => $item->get_code(),
					'discount'     => $item->get_discount(),
					'discount_tax' => $item->get_discount_tax(),
				);
				break;
		}
		$d['meta'] = $this->item_meta( $item );
		return $d;
	}

	private function customer( $order ) {
		$user = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : false;
		if ( ! $user ) {
			return '';
		}
		return array(
			'id'           => (int) $user->ID,
			'email'        => $user->user_email,
			'login'        => $user->user_login,
			'display_name' => $user->display_name,
			'first_name'   => (string) get_user_meta( $user->ID, 'first_name', true ),
			'last_name'    => (string) get_user_meta( $user->ID, 'last_name', true ),
			'roles'        => array_values( (array) $user->roles ),
			'registered'   => $user->user_registered,
		);
	}

	public function export_item( $id, array $columns ) {
		$order = wc_get_order( $id );
		$out   = array(
			'ID'           => $order->get_id(),
			'order_number' => (string) $order->get_order_number(),
			'customer'     => $this->customer( $order ),
		);
		foreach ( $columns as $column ) {
			switch ( $column ) {
				case 'status':
					$out[ $column ] = $order->get_status();
					break;
				case 'dates':
					$out[ $column ] = array(
						'created'   => self::date( $order->get_date_created() ),
						'modified'  => self::date( $order->get_date_modified() ),
						'paid'      => self::date( $order->get_date_paid() ),
						'completed' => self::date( $order->get_date_completed() ),
					);
					break;
				case 'billing':
					$out[ $column ] = $order->get_address( 'billing' );
					break;
				case 'shipping':
					$out[ $column ] = $order->get_address( 'shipping' );
					break;
				case 'payment':
					$out[ $column ] = array(
						'method'         => $order->get_payment_method(),
						'method_title'   => $order->get_payment_method_title(),
						'transaction_id' => $order->get_transaction_id(),
					);
					break;
				case 'totals':
					$out[ $column ] = array(
						'currency'          => $order->get_currency(),
						'prices_include_tax' => $order->get_prices_include_tax(),
						'discount_total'    => $order->get_discount_total(),
						'discount_tax'      => $order->get_discount_tax(),
						'shipping_total'    => $order->get_shipping_total(),
						'shipping_tax'      => $order->get_shipping_tax(),
						'cart_tax'          => $order->get_cart_tax(),
						'total'             => $order->get_total(),
					);
					break;
				case 'customer_note':
					$out[ $column ] = $order->get_customer_note();
					break;
				case 'technical':
					$out[ $column ] = array(
						'created_via'         => $order->get_created_via(),
						'order_key'           => $order->get_order_key(),
						'customer_ip_address' => $order->get_customer_ip_address(),
						'customer_user_agent' => $order->get_customer_user_agent(),
						'cart_hash'           => $order->get_cart_hash(),
					);
					break;
				case 'refunds':
					$out[ $column ] = $this->export_refunds( $order );
					break;
				case 'notes':
					$out[ $column ] = $this->export_notes( $id );
					break;
				default:
					if ( isset( self::ITEM_TYPES[ $column ] ) ) {
						$list = array();
						foreach ( $order->get_items( self::ITEM_TYPES[ $column ] ) as $item ) {
							$list[] = $this->item_data( $item, self::ITEM_TYPES[ $column ] );
						}
						$out[ $column ] = $list;
					}
			}
		}
		return $out;
	}

	private function export_refunds( $order ) {
		$out = array();
		foreach ( $order->get_refunds() as $refund ) {
			$user  = $refund->get_refunded_by() ? get_userdata( $refund->get_refunded_by() ) : false;
			$items = array();
			foreach ( array( 'line_item', 'shipping', 'fee' ) as $type ) {
				foreach ( $refund->get_items( $type ) as $item ) {
					$items[] = array( 'type' => $type ) + $this->item_data( $item, $type );
				}
			}
			$out[] = array(
				'id'               => $refund->get_id(),
				'amount'           => $refund->get_amount(),
				'reason'           => $refund->get_reason(),
				'date'             => self::date( $refund->get_date_created() ),
				'refunded_by'      => $user ? $user->user_email : '',
				'refunded_payment' => (bool) $refund->get_refunded_payment(),
				'items'            => $items,
				'meta'             => $this->item_meta( $refund ),
			);
		}
		return $out;
	}

	private function export_notes( $order_id ) {
		$out = array();
		if ( ! function_exists( 'wc_get_order_notes' ) ) {
			return $out;
		}
		foreach ( wc_get_order_notes( array( 'order_id' => $order_id, 'order_by' => 'date_created', 'order' => 'ASC' ) ) as $note ) {
			$out[] = array(
				'content'       => $note->content,
				'customer_note' => (bool) $note->customer_note,
				'added_by'      => $note->added_by,
				'date'          => self::date( $note->date_created ),
			);
		}
		return $out;
	}

	/* ---------- Import ---------- */

	/** Runs at the start of every import request: keeps historical orders from emailing customers or moving stock. */
	public function before_batch( array $ctx ) {
		if ( empty( $ctx['send_emails'] ) && function_exists( 'WC' ) ) {
			foreach ( WC()->mailer()->get_emails() as $email ) {
				add_filter( 'woocommerce_email_enabled_' . $email->id, '__return_false', 99 );
			}
		}
		if ( empty( $ctx['adjust_stock'] ) ) {
			add_filter( 'woocommerce_can_reduce_order_stock', '__return_false', 99 );
			add_filter( 'woocommerce_can_restore_order_stock', '__return_false', 99 );
			add_filter( 'woocommerce_payment_complete_reduce_order_stock', '__return_false', 99 );
			foreach ( array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded' ) as $status ) {
				remove_action( 'woocommerce_order_status_' . $status, 'wc_update_total_sales_counts' );
				remove_action( 'woocommerce_order_status_' . $status, 'wc_update_coupon_usage_counts' );
			}
			remove_action( 'woocommerce_order_status_changed', 'wc_update_coupon_usage_counts', 10 );
		}
	}

	private function find_order( $mark ) {
		$found = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => 'any',
				'meta_query' => array( array( 'key' => '_spinda_source', 'value' => $mark ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/** Roles from the file that may be given to an account created by this import. */
	private function safe_role( array $roles ) {
		foreach ( $roles as $role ) {
			$object = wp_roles()->get_role( $role );
			if ( $object && empty( $object->capabilities['manage_options'] ) && empty( $object->capabilities['edit_users'] ) ) {
				return $role;
			}
		}
		return wp_roles()->is_role( 'customer' ) ? 'customer' : get_option( 'default_role' );
	}

	/** @return int User ID, 0 for a guest order, -1 to skip the order. */
	private function resolve_customer( $customer, array &$ctx ) {
		if ( ! is_array( $customer ) || empty( $customer['email'] ) ) {
			return 0;
		}
		$user = get_user_by( 'email', sanitize_email( $customer['email'] ) );
		if ( $user ) {
			return (int) $user->ID;
		}
		if ( 'guest' === $ctx['missing_users'] ) {
			return 0;
		}
		if ( 'skip' === $ctx['missing_users'] ) {
			return -1;
		}
		$login = sanitize_user( $customer['login'], true );
		if ( '' === $login || username_exists( $login ) ) {
			$login = sanitize_user( $customer['email'], true );
		}
		$id = wp_insert_user(
			wp_slash(
				array(
					'user_login'      => $login,
					'user_email'      => sanitize_email( $customer['email'] ),
					'user_pass'       => wp_generate_password( 24 ),
					'display_name'    => $customer['display_name'],
					'first_name'      => $customer['first_name'],
					'last_name'       => $customer['last_name'],
					'user_registered' => $customer['registered'],
					'role'            => $this->safe_role( (array) $customer['roles'] ),
				)
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new Exception( 'Could not create the customer account ' . $customer['email'] . ': ' . $id->get_error_message() );
		}
		update_user_meta( $id, '_spinda_source', self::source_mark( $ctx, $customer['id'] ) );
		++$ctx['users_created'];
		return (int) $id;
	}

	/** Product on this site for an exported product reference: [product_id, variation_id]. */
	public function find_product( $ref, array $ctx ) {
		if ( ! is_array( $ref ) || empty( $ref['id'] ) ) {
			return 0;
		}
		foreach ( self::find_by_mark( 'post', self::source_mark( $ctx, $ref['id'] ) ) as $id ) {
			if ( in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
				return (int) $id;
			}
		}
		if ( ! empty( $ref['sku'] ) ) {
			$id = (int) wc_get_product_id_by_sku( $ref['sku'] );
			if ( $id ) {
				return $id;
			}
		}
		if ( ! empty( $ref['slug'] ) ) {
			$post = get_page_by_path( $ref['slug'], OBJECT, 'product' );
			if ( $post ) {
				return (int) $post->ID;
			}
		}
		return 0;
	}

	private function build_item( $type, array $d, array &$ctx, $number ) {
		$item = array(
			'line_item' => 'WC_Order_Item_Product',
			'shipping'  => 'WC_Order_Item_Shipping',
			'fee'       => 'WC_Order_Item_Fee',
			'tax'       => 'WC_Order_Item_Tax',
			'coupon'    => 'WC_Order_Item_Coupon',
		)[ $type ];
		$item = new $item();
		switch ( $type ) {
			case 'line_item':
				$item->set_name( $d['name'] );
				$product_id   = $this->find_product( $d['product'], $ctx );
				$variation_id = ! empty( $d['variation'] ) ? $this->find_product( $d['variation'], $ctx ) : 0;
				if ( $variation_id ) {
					$variation = wc_get_product( $variation_id );
					if ( $variation && $variation->get_parent_id() ) {
						$product_id = $variation->get_parent_id();
					}
				}
				if ( ! $product_id ) {
					$ctx['errors'][] = sprintf( "Order #%s: product '%s'%s was not found on this site; the line is kept without a product link.", $number, $d['name'], empty( $d['product']['sku'] ) ? '' : ' (SKU ' . $d['product']['sku'] . ')' );
				}
				$item->set_product_id( $product_id );
				$item->set_variation_id( $variation_id );
				$item->set_quantity( $d['quantity'] );
				$item->set_tax_class( $d['tax_class'] );
				$item->set_subtotal( $d['subtotal'] );
				$item->set_total( $d['total'] );
				break;
			case 'shipping':
				$item->set_method_title( $d['method_title'] );
				$item->set_method_id( $d['method_id'] );
				$item->set_instance_id( $d['instance_id'] );
				$item->set_total( $d['total'] );
				break;
			case 'fee':
				$item->set_name( $d['name'] );
				$item->set_tax_class( $d['tax_class'] );
				$item->set_tax_status( $d['tax_status'] );
				$item->set_total( $d['total'] );
				break;
			case 'tax':
				$item->set_rate_code( $d['rate_code'] );
				$item->set_rate_id( $d['rate_id'] );
				$item->set_label( $d['label'] );
				$item->set_compound( $d['compound'] );
				$item->set_tax_total( $d['tax_total'] );
				$item->set_shipping_tax_total( $d['shipping_tax_total'] );
				$item->set_rate_percent( $d['rate_percent'] );
				break;
			case 'coupon':
				$item->set_code( $d['code'] );
				$item->set_discount( $d['discount'] );
				$item->set_discount_tax( $d['discount_tax'] );
				break;
		}
		if ( isset( $d['taxes'] ) && in_array( $type, array( 'line_item', 'shipping', 'fee' ), true ) ) {
			$item->set_taxes( $d['taxes'] );
		}
		foreach ( (array) ( isset( $d['meta'] ) ? $d['meta'] : array() ) as $meta ) {
			$item->add_meta_data( $meta['key'], $meta['value'], false );
		}
		return $item;
	}

	public function import_item( array $row, array &$ctx ) {
		$number   = isset( $row['order_number'] ) ? $row['order_number'] : $row['ID'];
		$mark     = self::source_mark( $ctx, $row['ID'] );
		$existing = 'none' === $ctx['match'] ? 0 : $this->find_order( $mark );
		if ( $existing && 'skip' === $ctx['existing'] ) {
			return array( 'id' => $existing, 'action' => 'skipped' );
		}
		$customer_id = $this->resolve_customer( isset( $row['customer'] ) ? $row['customer'] : '', $ctx );
		if ( $customer_id < 0 ) {
			return array( 'id' => 0, 'action' => 'skipped' );
		}

		$order = $existing ? wc_get_order( $existing ) : new WC_Order();
		if ( ! $order ) {
			throw new Exception( 'The matching order could not be loaded.' );
		}
		if ( $existing ) {
			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$order->remove_order_items();
		}

		$order->set_customer_id( $customer_id );
		if ( ! empty( $row['status'] ) ) {
			$order->set_status( sanitize_key( $row['status'] ) );
		}
		if ( ! empty( $row['dates'] ) ) {
			$dates = $row['dates'];
			$order->set_date_created( empty( $dates['created'] ) ? null : $dates['created'] );
			$order->set_date_paid( empty( $dates['paid'] ) ? null : $dates['paid'] );
			$order->set_date_completed( empty( $dates['completed'] ) ? null : $dates['completed'] );
		}
		foreach ( array( 'billing', 'shipping' ) as $kind ) {
			if ( ! empty( $row[ $kind ] ) ) {
				$order->set_address( (array) $row[ $kind ], $kind );
			}
		}
		if ( ! empty( $row['payment'] ) ) {
			$order->set_payment_method( $row['payment']['method'] );
			$order->set_payment_method_title( $row['payment']['method_title'] );
			$order->set_transaction_id( $row['payment']['transaction_id'] );
		}
		if ( isset( $row['customer_note'] ) ) {
			$order->set_customer_note( $row['customer_note'] );
		}
		if ( ! empty( $row['technical'] ) ) {
			$t = $row['technical'];
			$order->set_created_via( $t['created_via'] );
			if ( ! empty( $t['order_key'] ) ) {
				$order->set_order_key( $t['order_key'] );
			}
			$order->set_customer_ip_address( $t['customer_ip_address'] );
			$order->set_customer_user_agent( $t['customer_user_agent'] );
			$order->set_cart_hash( $t['cart_hash'] );
		}

		$source_ids = array();
		foreach ( self::ITEM_TYPES as $column => $type ) {
			foreach ( (array) ( isset( $row[ $column ] ) ? $row[ $column ] : array() ) as $d ) {
				$order->add_item( $this->build_item( $type, $d, $ctx, $number ) );
				$source_ids[ $type ][] = $d['id'];
			}
		}
		if ( ! empty( $row['totals'] ) ) {
			$t = $row['totals'];
			$order->set_currency( $t['currency'] );
			$order->set_prices_include_tax( ! empty( $t['prices_include_tax'] ) );
			$order->set_discount_total( $t['discount_total'] );
			$order->set_discount_tax( $t['discount_tax'] );
			$order->set_shipping_total( $t['shipping_total'] );
			$order->set_shipping_tax( $t['shipping_tax'] );
			$order->set_cart_tax( $t['cart_tax'] );
			$order->set_total( $t['total'] );
		} elseif ( ! empty( $row['line_items'] ) ) {
			$order->calculate_totals( false );
		}
		$order->update_meta_data( '_spinda_source', $mark );
		$order->update_meta_data( '_spinda_source_number', (string) $number );

		$id = $order->save();
		if ( ! $id ) {
			throw new Exception( 'WooCommerce could not save the order.' );
		}

		// Source item IDs to new item IDs, so refund lines can point at the right order line.
		$map = array();
		foreach ( $source_ids as $type => $ids ) {
			$new = array_values( $order->get_items( $type ) );
			foreach ( $ids as $i => $source ) {
				if ( isset( $new[ $i ] ) ) {
					$map[ $source ] = $new[ $i ]->get_id();
				}
			}
		}
		if ( array_key_exists( 'notes', $row ) ) {
			$this->import_notes( $id, (array) $row['notes'], ! $existing );
		}
		if ( ! empty( $row['refunds'] ) ) {
			$this->import_refunds( $order, (array) $row['refunds'], $map, $ctx, $number );
		}
		foreach ( $row as $column => $value ) {
			if ( 0 === strpos( $column, 'meta:' ) ) {
				$source            = substr( $column, 5 );
				$ctx['source_key'] = $source;
				$target            = isset( $ctx['map'][ $column ] ) && '' !== $ctx['map'][ $column ] ? $ctx['map'][ $column ] : $source;
				Spinda_Meta::import_cell( 'order', $id, $target, $value, $ctx );
			}
		}
		return array( 'id' => $id, 'action' => $existing ? 'updated' : 'created' );
	}

	private function import_notes( $order_id, array $notes, $new_order ) {
		if ( ! function_exists( 'wc_get_order_notes' ) ) {
			return;
		}
		$have = array();
		foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			if ( $new_order ) {
				// Status notes WooCommerce wrote while saving; the exported history replaces them.
				wc_delete_order_note( $note->id );
			} else {
				$have[ md5( $note->content . self::date( $note->date_created ) ) ] = true;
			}
		}
		foreach ( $notes as $note ) {
			if ( isset( $have[ md5( $note['content'] . $note['date'] ) ] ) ) {
				continue;
			}
			$comment = wp_insert_comment(
				wp_slash(
					array(
						'comment_post_ID'  => $order_id,
						'comment_author'   => $note['added_by'] ? $note['added_by'] : 'WooCommerce',
						'comment_content'  => $note['content'],
						'comment_agent'    => 'WooCommerce',
						'comment_type'     => 'order_note',
						'comment_parent'   => 0,
						'comment_approved' => 1,
						'comment_date'     => $note['date'] ? wp_date( 'Y-m-d H:i:s', strtotime( $note['date'] ) ) : current_time( 'mysql' ),
					)
				)
			);
			if ( $comment ) {
				add_comment_meta( $comment, 'is_customer_note', empty( $note['customer_note'] ) ? 0 : 1 );
			}
		}
	}

	private function import_refunds( $order, array $refunds, array $map, array &$ctx, $number ) {
		foreach ( $refunds as $r ) {
			$refund = new WC_Order_Refund();
			$refund->set_parent_id( $order->get_id() );
			$refund->set_currency( $order->get_currency() );
			$refund->set_amount( $r['amount'] );
			$refund->set_total( -1 * abs( (float) $r['amount'] ) );
			$refund->set_reason( $r['reason'] );
			if ( ! empty( $r['date'] ) ) {
				$refund->set_date_created( $r['date'] );
			}
			if ( ! empty( $r['refunded_by'] ) ) {
				$user = get_user_by( 'email', $r['refunded_by'] );
				$refund->set_refunded_by( $user ? $user->ID : get_current_user_id() );
			}
			$refund->set_refunded_payment( ! empty( $r['refunded_payment'] ) );
			foreach ( (array) $r['items'] as $d ) {
				$item = $this->build_item( $d['type'], $d, $ctx, $number );
				foreach ( $item->get_meta_data() as $meta ) {
					$data = $meta->get_data();
					if ( '_refunded_item_id' === $data['key'] && isset( $map[ $data['value'] ] ) ) {
						$item->update_meta_data( '_refunded_item_id', $map[ $data['value'] ] );
					}
				}
				$refund->add_item( $item );
			}
			foreach ( (array) ( isset( $r['meta'] ) ? $r['meta'] : array() ) as $meta ) {
				$refund->add_meta_data( $meta['key'], $meta['value'], false );
			}
			$refund->save();
		}
	}

	/**
	 * Read the whole file once before importing: which customers and products
	 * exist on this site already, and which would have to be created or left unlinked.
	 */
	public function inspect( $path, $offset, array $header ) {
		$ctx       = array( 'source_site' => isset( $header['site'] ) ? $header['site'] : '' );
		$customers = array();
		$products  = array();
		$guest     = 0;
		$orders    = 0;
		$pos       = $offset;
		do {
			$chunk = Spinda_JSON::read( $path, $pos, 200 );
			$pos   = $chunk['offset'];
			foreach ( $chunk['rows'] as $pair ) {
				$row = $pair[1];
				++$orders;
				$c = isset( $row['customer'] ) ? $row['customer'] : '';
				if ( is_array( $c ) && ! empty( $c['email'] ) ) {
					$key = strtolower( $c['email'] );
					if ( ! isset( $customers[ $key ] ) ) {
						$customers[ $key ] = array(
							'email'  => $c['email'],
							'login'  => $c['login'],
							'name'   => trim( $c['first_name'] . ' ' . $c['last_name'] ),
							'roles'  => (array) $c['roles'],
							'orders' => 0,
						);
					}
					++$customers[ $key ]['orders'];
				} else {
					++$guest;
				}
				foreach ( (array) ( isset( $row['line_items'] ) ? $row['line_items'] : array() ) as $d ) {
					$ref = isset( $d['variation'] ) && is_array( $d['variation'] ) ? $d['variation'] : $d['product'];
					$k   = isset( $ref['id'] ) ? (int) $ref['id'] : 0;
					if ( $k && ! isset( $products[ $k ] ) ) {
						$products[ $k ] = array( 'name' => $d['name'], 'sku' => isset( $ref['sku'] ) ? $ref['sku'] : '', 'found' => (bool) $this->find_product( $ref, $ctx ) || ( ! empty( $d['variation'] ) && (bool) $this->find_product( $d['product'], $ctx ) ) );
					}
				}
			}
		} while ( ! $chunk['eof'] );

		$list    = array();
		$summary = array( 'found' => 0, 'missing' => 0, 'role_differs' => 0 );
		$roles   = array();
		foreach ( $customers as $c ) {
			$user = get_user_by( 'email', $c['email'] );
			if ( $user ) {
				$local  = (array) $user->roles;
				$status = ( array_diff( $c['roles'], $local ) || array_diff( $local, $c['roles'] ) ) ? 'role_differs' : 'found';
				++$summary['found'];
				if ( 'role_differs' === $status ) {
					++$summary['role_differs'];
				}
			} else {
				$status = 'missing';
				$local  = array();
				++$summary['missing'];
			}
			foreach ( $c['roles'] as $role ) {
				if ( ! wp_roles()->is_role( $role ) ) {
					$roles[ $role ] = true;
				}
			}
			$list[] = $c + array( 'status' => $status, 'local_roles' => $local );
		}
		usort(
			$list,
			function ( $a, $b ) {
				$rank = array( 'missing' => 0, 'role_differs' => 1, 'found' => 2 );
				return $rank[ $a['status'] ] <=> $rank[ $b['status'] ];
			}
		);
		$lost = array_filter(
			$products,
			function ( $p ) {
				return ! $p['found'];
			}
		);
		return array(
			'orders'        => $orders,
			'guest_orders'  => $guest,
			'customers'     => array_slice( $list, 0, 500 ),
			'summary'       => $summary + array( 'total' => count( $list ) ),
			'unknown_roles' => array_keys( $roles ),
			'products'      => array( 'total' => count( $products ), 'missing' => count( $lost ), 'list' => array_slice( array_values( $lost ), 0, 50 ) ),
		);
	}
}
