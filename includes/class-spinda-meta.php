<?php
/**
 * Meta discovery and portable encoding, aware of ACF / SCF field types.
 *
 * Values that point at something on the source site (media, posts, terms, users)
 * are written as portable descriptors and turned back into local IDs on import.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Meta {

	const COMPLEX = array( 'repeater', 'group', 'flexible_content', 'clone' );

	/** Keys that must never travel between sites. */
	public static function is_blocked( $kind, $key ) {
		if ( preg_match( '/^(_edit_lock|_edit_last|_wp_old_slug|_wp_old_date|_wp_trash_|_spinda_|_oembed_|_transient_|_pingme|_encloseme)/', $key ) ) {
			return true;
		}
		if ( 'order' === $kind ) {
			return (bool) preg_match( '/^(_billing_|_shipping_|_order_key$|_cart_hash$)/', $key );
		}
		if ( 'user' === $kind ) {
			return (bool) preg_match( '/(capabilities|user_level|session_tokens|_application_passwords|user-settings|dashboard_quick_press_last_post_id|default_password_nag)/i', $key );
		}
		return false;
	}

	public static function all( $kind, $id ) {
		if ( 'order' === $kind ) {
			$out   = array();
			$order = wc_get_order( $id );
			foreach ( $order ? $order->get_meta_data() : array() as $meta ) {
				$data                  = $meta->get_data();
				$out[ $data['key'] ][] = $data['value'];
			}
			return $out;
		}
		$raw = get_metadata( $kind, $id );
		$out = array();
		foreach ( (array) $raw as $key => $values ) {
			$out[ $key ] = array_map( 'maybe_unserialize', $values );
		}
		return $out;
	}

	/** ACF / SCF definition for a field key; clone keys look like field_a_field_b. */
	public static function field( $field_key ) {
		if ( ! function_exists( 'acf_get_field' ) || ! is_string( $field_key ) || 0 !== strpos( $field_key, 'field_' ) ) {
			return null;
		}
		$field = acf_get_field( $field_key );
		if ( ! $field ) {
			$last = strrpos( $field_key, 'field_' );
			if ( $last > 0 ) {
				$field = acf_get_field( substr( $field_key, $last ) );
			}
		}
		return $field ? $field : null;
	}

	/** Names of the meta rows that belong to a repeater, group, flexible content or clone field. */
	public static function children( $key, array $field, array $all_keys ) {
		$out = array();
		if ( ! in_array( $field['type'], self::COMPLEX, true ) ) {
			return $out;
		}
		$names = array();
		if ( ! empty( $field['sub_fields'] ) ) {
			foreach ( $field['sub_fields'] as $sub ) {
				$names[] = preg_quote( $sub['name'], '/' );
			}
		}
		$q = preg_quote( $key, '/' );
		if ( in_array( $field['type'], array( 'repeater', 'flexible_content' ), true ) ) {
			$pattern = "/^{$q}_\d+_/";
		} else {
			$pattern = $names ? "/^{$q}_(" . implode( '|', $names ) . ')($|_)/' : null;
		}
		if ( $pattern ) {
			foreach ( $all_keys as $candidate ) {
				if ( preg_match( $pattern, $candidate ) ) {
					$out[] = $candidate;
				}
			}
		}
		return $out;
	}

	/**
	 * Turn the meta keys found in the database into the list shown in the UI.
	 * Sub-rows of complex fields and ACF "_name => field_x" references are folded into their parent.
	 *
	 * @param array $found key => ['count'=>int,'sample'=>mixed,'ref'=>string].
	 */
	public static function describe_keys( $kind, array $found ) {
		$all    = array_keys( $found );
		$hidden = array();
		$list   = array();
		foreach ( $found as $key => $info ) {
			if ( isset( $found[ '_' . $key ] ) && 0 === strpos( (string) $found[ '_' . $key ]['ref'], 'field_' ) ) {
				$hidden[ '_' . $key ] = true;
			}
		}
		foreach ( $found as $key => $info ) {
			$ref   = isset( $found[ '_' . $key ] ) ? $found[ '_' . $key ]['ref'] : '';
			$field = self::field( $ref );
			if ( $field ) {
				foreach ( self::children( $key, $field, $all ) as $child ) {
					$hidden[ $child ]       = true;
					$hidden[ '_' . $child ] = true;
				}
			}
		}
		foreach ( $found as $key => $info ) {
			if ( isset( $hidden[ $key ] ) || self::is_blocked( $kind, $key ) ) {
				continue;
			}
			$ref    = isset( $found[ '_' . $key ] ) ? $found[ '_' . $key ]['ref'] : '';
			$field  = self::field( $ref );
			$is_acf = 0 === strpos( (string) $ref, 'field_' );
			$sample = is_scalar( $info['sample'] ) ? (string) $info['sample'] : wp_json_encode( $info['sample'] );
			$list[] = array(
				'key'    => (string) $key,
				'label'  => $field ? $field['label'] : (string) $key,
				'group'  => $is_acf ? 'acf' : ( '_' === substr( $key, 0, 1 ) ? 'hidden' : 'custom' ),
				'type'   => $field ? $field['type'] : '',
				'count'  => (int) $info['count'],
				'sample' => function_exists( 'mb_substr' ) ? mb_substr( (string) $sample, 0, 80 ) : substr( (string) $sample, 0, 80 ),
			);
		}
		usort(
			$list,
			function ( $a, $b ) {
				return strcmp( $a['group'] . $a['key'], $b['group'] . $b['key'] );
			}
		);
		return $list;
	}

	/**
	 * Encode one selected meta key of an object into a JSON value.
	 *
	 * @param array  $all     All meta of the object (from self::all()).
	 * @param string $treat   '' (automatic) or 'media' (value holds attachment IDs).
	 */
	public static function export_cell( array $all, $key, $treat = '' ) {
		if ( ! isset( $all[ $key ] ) ) {
			return '';
		}
		$ref   = isset( $all[ '_' . $key ][0] ) && is_string( $all[ '_' . $key ][0] ) ? $all[ '_' . $key ][0] : '';
		$ref   = 0 === strpos( $ref, 'field_' ) ? $ref : '';
		$field = self::field( $ref );

		$values = array();
		foreach ( $all[ $key ] as $value ) {
			$values[] = self::encode( $key, $value, $field, $treat );
		}
		$value = 1 === count( $values ) ? $values[0] : array(
			'__spinda' => 'multi',
			'values'   => $values,
		);

		if ( $ref ) {
			$rows = array();
			foreach ( $field ? self::children( $key, $field, array_keys( $all ) ) : array() as $child ) {
				$child_ref      = isset( $all[ '_' . $child ][0] ) ? (string) $all[ '_' . $child ][0] : '';
				$rows[ $child ] = array(
					'ref'   => $child_ref,
					'value' => self::encode( $child, $all[ $child ][0], self::field( $child_ref ), $treat ),
				);
			}
			$value = array(
				'__spinda' => 'acf',
				'ref'      => $ref,
				'value'    => $value,
				'rows'     => $rows,
			);
		}
		return self::to_cell( $value );
	}

	/** Values are stored as native JSON, so nothing needs escaping. */
	public static function to_cell( $value ) {
		if ( is_object( $value ) ) {
			return '';
		}
		return is_array( $value ) ? $value : (string) $value;
	}

	public static function from_cell( $cell ) {
		return $cell;
	}

	private static function encode( $key, $value, $field, $treat ) {
		$type = $field ? $field['type'] : '';

		if ( 'media' === $treat || in_array( $type, array( 'image', 'file', 'gallery' ), true ) || in_array( $key, array( '_thumbnail_id', 'thumbnail_id', '_product_image_gallery' ), true ) ) {
			return self::encode_ids( $value, array( 'Spinda_Media', 'describe' ), '_product_image_gallery' === $key );
		}
		if ( in_array( $type, array( 'post_object', 'relationship', 'page_link' ), true ) ) {
			return self::encode_ids( $value, array( __CLASS__, 'describe_post' ) );
		}
		if ( 'taxonomy' === $type ) {
			return self::encode_ids( $value, array( __CLASS__, 'describe_term' ) );
		}
		if ( 'user' === $type ) {
			return self::encode_ids( $value, array( __CLASS__, 'describe_user' ) );
		}
		return self::strip_objects( $value );
	}

	/** Replace IDs (scalar, list or comma separated) with descriptors; anything else is kept. */
	private static function encode_ids( $value, $describe, $csv = false ) {
		if ( $csv && is_string( $value ) && '' !== $value ) {
			return array(
				'__spinda' => 'idlist',
				'items'    => self::encode_ids( explode( ',', $value ), $describe ),
			);
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = self::encode_ids( $v, $describe );
			}
			return $out;
		}
		if ( is_numeric( $value ) ) {
			$described = call_user_func( $describe, (int) $value );
			if ( $described ) {
				return $described;
			}
		}
		return $value;
	}

	public static function describe_post( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return null;
		}
		if ( 'attachment' === $post->post_type ) {
			return Spinda_Media::describe( $id );
		}
		return array(
			'__spinda' => 'post',
			'id'       => (int) $post->ID,
			'type'     => $post->post_type,
			'slug'     => $post->post_name,
		);
	}

	public static function describe_term( $id ) {
		$term = get_term( $id );
		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}
		return array(
			'__spinda' => 'term',
			'taxonomy' => $term->taxonomy,
			'slug'     => $term->slug,
			'name'     => $term->name,
		);
	}

	public static function describe_user( $id ) {
		$user = get_userdata( $id );
		return $user ? array(
			'__spinda' => 'user',
			'login'    => $user->user_login,
			'email'    => $user->user_email,
		) : null;
	}

	private static function strip_objects( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'strip_objects' ), $value );
		}
		return is_object( $value ) ? '' : $value;
	}

	/** Turn descriptors back into local values. */
	public static function decode( $value, $object_id, array &$ctx ) {
		$parent = 'post' === $ctx['kind'] ? $object_id : 0;

		if ( ! is_array( $value ) ) {
			if ( is_string( $value ) ) {
				$value = Spinda_Media::localize_html( $value, $parent, $ctx );
				// HTML in meta is kept as exported unless the import was started without that permission.
				if ( empty( $ctx['unfiltered'] ) ) {
					$value = wp_kses_post( $value );
				}
			}
			return $value;
		}

		$tag = isset( $value['__spinda'] ) ? $value['__spinda'] : '';
		switch ( $tag ) {
			case 'media':
				$id = Spinda_Media::import( $value['url'], $parent, $ctx, $value );
				// Keep the URL when the file cannot be copied, so nothing is silently lost.
				return $id ? $id : esc_url_raw( $value['url'] );

			case 'post':
				$id = Spinda_Type::find_post( $value, $ctx );
				if ( ! $id ) {
					$ctx['unresolved'] = true;
				}
				return $id ? $id : '';

			case 'term':
				$term = get_term_by( 'slug', $value['slug'], $value['taxonomy'] );
				if ( $term ) {
					return (int) $term->term_id;
				}
				$ctx['unresolved'] = true;
				return '';

			case 'user':
				$user = get_user_by( 'email', $value['email'] );
				$user = $user ? $user : get_user_by( 'login', $value['login'] );
				return $user ? (int) $user->ID : '';

			case 'idlist':
				return implode( ',', array_filter( (array) self::decode( $value['items'], $object_id, $ctx ), 'is_numeric' ) );

			default:
				$out = array();
				foreach ( $value as $k => $v ) {
					$out[ $k ] = self::decode( $v, $object_id, $ctx );
				}
				return $out;
		}
	}

	/** Write one JSON value into the meta key $key of an object. */
	public static function import_cell( $kind, $object_id, $key, $cell, array &$ctx ) {
		if ( self::is_blocked( $kind, $key ) ) {
			return;
		}
		if ( '' === $cell || null === $cell || array() === $cell ) {
			if ( ! empty( $ctx['clear_empty'] ) ) {
				self::erase( $kind, $object_id, $key );
			}
			return;
		}
		$ctx['kind'] = $kind;
		$data        = self::from_cell( $cell );

		if ( is_array( $data ) && isset( $data['__spinda'] ) && 'acf' === $data['__spinda'] ) {
			// Remove rows left over from a longer repeater before writing the new ones.
			$existing = self::all( $kind, $object_id );
			foreach ( array_keys( $existing ) as $old ) {
				if ( preg_match( '/^' . preg_quote( $key, '/' ) . '_\d+_/', $old ) ) {
					self::erase( $kind, $object_id, $old );
					self::erase( $kind, $object_id, '_' . $old );
				}
			}
			foreach ( (array) $data['rows'] as $child => $row ) {
				// Sub-rows follow the parent when it is renamed.
				$source = isset( $ctx['source_key'] ) ? $ctx['source_key'] : $key;
				if ( 0 !== strpos( $child, $source . '_' ) ) {
					continue;
				}
				$target = $key . substr( $child, strlen( $source ) );
				self::set( $kind, $object_id, $target, self::decode( $row['value'], $object_id, $ctx ) );
				if ( 0 === strpos( (string) $row['ref'], 'field_' ) ) {
					self::set( $kind, $object_id, '_' . $target, $row['ref'] );
				}
			}
			self::set( $kind, $object_id, '_' . $key, $data['ref'] );
			$data = $data['value'];
		}

		if ( is_array( $data ) && isset( $data['__spinda'] ) && 'multi' === $data['__spinda'] ) {
			self::erase( $kind, $object_id, $key );
			foreach ( $data['values'] as $value ) {
				self::append( $kind, $object_id, $key, self::decode( $value, $object_id, $ctx ) );
			}
			return;
		}
		self::set( $kind, $object_id, $key, self::decode( $data, $object_id, $ctx ) );
	}

	private static function set( $kind, $object_id, $key, $value ) {
		// Checked again here: sub-row keys are assembled from file content.
		if ( self::is_blocked( $kind, $key ) ) {
			return;
		}
		if ( 'order' === $kind ) {
			$order = wc_get_order( $object_id );
			if ( $order ) {
				$order->update_meta_data( $key, $value );
				$order->save_meta_data();
			}
			return;
		}
		update_metadata( $kind, $object_id, wp_slash( $key ), wp_slash( $value ) );
	}

	/** Orders are read and written through WooCommerce, so HPOS and legacy storage both work. */
	private static function erase( $kind, $object_id, $key ) {
		if ( 'order' === $kind ) {
			$order = wc_get_order( $object_id );
			if ( $order ) {
				$order->delete_meta_data( $key );
				$order->save_meta_data();
			}
			return;
		}
		delete_metadata( $kind, $object_id, wp_slash( $key ) );
	}

	private static function append( $kind, $object_id, $key, $value ) {
		if ( 'order' === $kind ) {
			$order = wc_get_order( $object_id );
			if ( $order ) {
				$order->add_meta_data( $key, $value, false );
				$order->save_meta_data();
			}
			return;
		}
		add_metadata( $kind, $object_id, wp_slash( $key ), wp_slash( $value ) );
	}
}
